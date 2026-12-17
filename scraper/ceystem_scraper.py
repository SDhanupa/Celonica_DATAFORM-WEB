"""CEYSTEM low-cost component scraper.

Reads the "CEYSTEM 97,000 Component Low Cost Scraper Template" workbook and,
for every row with a name, finds a Wikipedia source, writes a short
description and key facts, and finds 2 images (Wikimedia Commons, then
Openverse) with their licence and attribution.

Low cost: text comes from free APIs and is summarised by rules. DeepSeek is
called only when the rules are not enough (AI_Mode = EXCEPTIONS_ONLY) or for
every row (--ai always). It only gets the 1,200-character source excerpt.

    python ceystem_scraper.py "input.xlsx" --sheets Location --limit 20
"""
import argparse
import datetime as dt
import os
import re
import signal
import sys
import threading
from concurrent.futures import ThreadPoolExecutor, as_completed

import deepseek
import sources
import workbook

HERE = os.path.dirname(os.path.abspath(__file__))
TODAY = dt.date.today().isoformat()
DONE_STATUSES = {"READY", "NEEDS_REVIEW", "VERIFIED", "REJECTED"}
GEO_COLUMNS = ["GN_Division", "DS_Division", "District", "Province"]
AI_MIN_TOKENS = 900  # RUN_CONFIG suggests 180, too few for 70-150 words + facts in JSON


# ---------------------------------------------------------------- text helpers

def words(text):
    return re.findall(r"[\w'-]+", text or "")


def norm(text):
    return " ".join(w.lower() for w in words(text))


def sentences(text):
    text = re.sub(r"\s+", " ", text or "").strip()
    return [s.strip() for s in re.split(r"(?<=[.!?])\s+(?=[A-Z0-9\"'(])", text) if s.strip()]


def trim_words(text, limit):
    """Whole sentences up to `limit` words (cut mid-sentence only if the first is too long)."""
    out, n = [], 0
    for s in sentences(text):
        w = len(words(s))
        if n + w > limit:
            break
        out.append(s)
        n += w
    if not out and text:
        out = [" ".join((text or "").split()[:limit]) + "…"]
    return " ".join(out)


def rule_key_facts(text, skip, count=5):
    facts = []
    for s in sentences(text):
        if s in skip or not 5 <= len(words(s)) <= 35:
            continue
        facts.append(s)
        if len(facts) == count:
            break
    return facts


def word_target(component):
    return (50, 90) if component in ("Person", "Time") else (70, 150)


# ---------------------------------------------------------------- matching

def geography(rec):
    parts = [rec.get(c) for c in GEO_COLUMNS if rec.get(c)]
    if rec.get("Address_or_Area"):
        parts.insert(0, rec["Address_or_Area"])
    return [str(p) for p in parts]


def build_queries(rec, component):
    name = str(rec.get("Name_EN") or rec.get("Name_SI") or rec.get("Name_TA")).strip()
    if rec.get("Search_Query"):
        first = str(rec["Search_Query"])
    else:
        context = geography(rec)[:1]
        path = str(rec.get("Classification_Path") or "")
        if path and component != "Location":
            last = re.split(r"[>/|»]", path)[-1].strip()
            if last and len(words(last)) <= 4:
                context.append(last)
        first = " ".join([name] + context + ["Sri Lanka"])
    queries = [first, f"{name} Sri Lanka", name]
    return name, list(dict.fromkeys(q for q in queries if q.strip()))


def score_page(name, page, rec):
    """0..1 confidence that the page is about this record."""
    n, title = norm(name), norm(re.sub(r"\(.*?\)", "", page["title"]))
    name_tokens, title_tokens = set(n.split()), set(title.split())
    if page.get("exact") or title == n or title.startswith(n + " ") or norm(page["title"]).startswith(n + " "):
        s = 0.5
    elif name_tokens and name_tokens <= title_tokens:
        s = 0.4
    elif name_tokens & title_tokens:
        s = 0.2
    else:
        return 0.0
    text = norm(page["intro"] + " " + page["text"][:3000])
    geo = geography(rec)
    # A district or province was given but the article names none of them: probably a
    # different place with the same name, so it must not reach READY on its own.
    if geo:
        if any(norm(g) in text for g in geo):
            s += 0.3
    elif "sri lanka" in text:
        s += 0.2
    if len(words(page["intro"])) >= 40:
        s += 0.15
    if page.get("lat") is not None:
        s += 0.05
    return round(min(s, 1.0), 2)


def find_source(rec, component):
    name, queries = build_queries(rec, component)
    best, tried = None, set()
    # An article with exactly this name (or a redirect from it) is the strongest match
    try:
        page = sources.wikipedia_page(name)
    except sources.SourceError:
        page = None
    if page and not page["disambiguation"] and page["intro"]:
        page["exact"] = True
        page["score"] = score_page(name, page, rec)
        best = page
        tried.add(page["title"])
        if best["score"] >= 0.7:
            return name, queries[0], best
    for q in queries:
        try:
            titles = sources.wikipedia_search(q, limit=5)
        except sources.SourceError:
            continue
        titles = sorted((t for t in titles if t not in tried),
                        key=lambda t: -len(set(norm(name).split()) & set(norm(t).split())))[:2]
        for t in titles:
            tried.add(t)
            try:
                page = sources.wikipedia_page(t)
            except sources.SourceError:
                continue
            if not page or page["disambiguation"] or not page["intro"]:
                continue
            page["score"] = score_page(name, page, rec)
            if not best or page["score"] > best["score"]:
                best = page
        if best and best["score"] >= 0.7:
            break
    return name, queries[0], best


def level(score):
    return "HIGH" if score >= 0.85 else "MEDIUM" if score >= 0.7 else "LOW"


# ---------------------------------------------------------------- AI

def ai_prompt(component, rec, name, page, lib, specific, max_chars):
    lo, hi = word_target(component)
    base = lib.get(component, {}).get("prompt") or (
        f"Using only the source excerpt, describe this {component.lower()} record in {lo}-{hi} words.")
    excerpt = (page["intro"] + "\n" + page["text"][len(page["intro"]):])[:max_chars]
    known = {k: rec.get(k) for k in ("CEYSTEM_CODE", "Classification_Code", "Classification_Path",
                                     "Geography_Code", *GEO_COLUMNS) if rec.get(k)}
    fields = ", ".join(f'"{c}"' for c in specific)
    return (
        f"{base}\n\n"
        f"Record: {name} | Component: {component} | Known codes: {known}\n"
        f"Source: {page['title']} ({page['url']})\n"
        f"Source excerpt:\n\"\"\"\n{excerpt}\n\"\"\"\n\n"
        "Return JSON with these keys:\n"
        f'"is_same_entity": true if the excerpt is about this record, else false;\n'
        f'"description": {lo}-{hi} words; "key_facts": 3-5 short facts; "types": list; '
        '"function_or_use": string; "related_components": list of related places, people, '
        'organisations etc. named in the excerpt;\n'
        f'"fields": object with keys {fields}, each at most 20 words (null when the excerpt does not state it);\n'
        '"confidence": number 0-1; "missing_fields": list.'
    )


# ---------------------------------------------------------------- one record

class Settings:
    pass


def process(rec, component, row, opt):
    """Runs in a worker thread. Returns {values, overwrite, notes, used_ai} for the row."""
    name, query, page = find_source(rec, component)
    v = {"Component": component, "Search_Query": query, "Retrieved_Date": TODAY}
    notes = []
    if not page or page["score"] < 0.3:
        v.update(Summary_Method="NOT_CREATED", Confidence="LOW", Review_Status="NEEDS_REVIEW")
        notes.append("No matching Wikipedia source found; add an official source by hand.")
        page = None
    else:
        score = page["score"]
        lo, hi = word_target(component)
        desc = trim_words(page["intro"], hi)
        facts = rule_key_facts(page["intro"] + " " + page["text"][len(page["intro"]):3000],
                               set(sentences(desc)))
        v.update({
            "Source_Title": page["title"], "Source_URL": page["url"], "Source_Name": "Wikipedia",
            "Source_Type": "WIKIPEDIA", "Source_Excerpt": trim_words(page["intro"], 60)[:400],
            "Basic_Description_100_150w": desc, "Summary_Method": "RULE_BASED",
        })
        for i, f in enumerate(facts, 1):
            v[f"Key_Facts_{i}"] = f

        need_ai = opt.ai == "always" or (opt.ai == "exceptions" and (
            score < opt.review_threshold or len(words(desc)) < lo or len(facts) < 3))
        if need_ai and opt.ds:
            r = opt.ds.chat_json(ai_prompt(component, rec, name, page, opt.lib, opt.specific[component],
                                           opt.max_chars), max_tokens=opt.max_tokens)
            if r and r.get("is_same_entity") is False:
                notes.append(f"AI: the closest source {page['url']} is about a different "
                             f"{component.lower()}; add a correct source by hand.")
                for k in [k for k in v if k.startswith(("Key_Facts_", "Source_"))] + ["Basic_Description_100_150w"]:
                    v.pop(k, None)
                v["Summary_Method"] = "NOT_CREATED"
                score, page = 0.0, None
            elif r:
                if r.get("description"):
                    v["Basic_Description_100_150w"] = str(r["description"]).strip()
                for i in range(1, 6):
                    v.pop(f"Key_Facts_{i}", None)
                for i, f in enumerate((r.get("key_facts") or [])[:5], 1):
                    v[f"Key_Facts_{i}"] = str(f)
                v["Types_or_Categories"] = r.get("types") or None
                v["Main_Function_or_Use"] = r.get("function_or_use")
                v["Related_Components"] = r.get("related_components") or None
                for k, val in (r.get("fields") or {}).items():
                    if k in opt.specific[component] and val not in (None, "", "null"):
                        v[k] = "; ".join(map(str, val)) if isinstance(val, list) else val
                try:
                    score = round((score + float(r.get("confidence", score))) / 2, 2)
                except (TypeError, ValueError):
                    pass
                if r.get("missing_fields"):
                    notes.append(("Missing: " + ", ".join(map(str, r["missing_fields"])))[:300] + ".")
                v["Summary_Method"] = "AI_ASSISTED"
            else:
                notes.append("AI returned no usable JSON; rule-based text kept.")
        if page and component == "Location" and score >= opt.review_threshold:
            if page.get("lat") is not None:  # never guess coordinates: only a trusted match gives them
                v["Latitude"], v["Longitude"] = round(page["lat"], 6), round(page["lon"], 6)
            if "sri lanka" in norm(page["intro"]):
                v["Country"] = "Sri Lanka"
        v["Confidence"] = level(score)
        v["Review_Status"] = "READY" if score >= opt.review_threshold else "NEEDS_REVIEW"
        if score < opt.review_threshold:
            notes.append(f"Match score {score:.2f} is below {opt.review_threshold:.2f}.")

    # Images: Wikipedia lead image, then Commons, then Openverse
    if opt.images:
        img_query = page["title"] if page else build_queries(rec, component)[1][0]
        imgs = sources.find_images(img_query, page.get("image_file") if page else None, opt.images)
        for i, img in enumerate(imgs[:2]):
            p = "Image_" if i == 0 else "Image_2_"
            v.update({p + "URL": img["url"], p + "Page_URL": img["page_url"], p + "Creator": img["creator"],
                      p + "Licence": img["licence"], p + "Attribution": img["attribution"]})
            if opt.download:
                ident = re.sub(r"[^\w.-]+", "_", str(rec.get("CEYSTEM_ID") or f"row{row}"))
                ext = os.path.splitext(img["url"].split("?")[0])[1].lower()
                ext = ext if ext in (".jpg", ".jpeg", ".png", ".webp") else ".jpg"
                folder = os.path.join(opt.image_dir, component)
                os.makedirs(folder, exist_ok=True)
                path = os.path.join(folder, f"{ident}_{i + 1}{ext}")
                if os.path.exists(path) or sources.download(img["url"], path):
                    v["Image_Local_File" if i == 0 else "Image_2_Local_File"] = os.path.relpath(path, opt.out_dir)
        if imgs and not page:
            notes.append("Images were found by name only and may show another place or thing.")
        if imgs:
            notes.append(f"{len(imgs)} image(s) found: check each licence before reuse.")
        else:
            notes.append("No image found.")
    v["Reviewer_Notes"] = " ".join(notes)
    # Our own status columns may be rewritten on a re-run; data columns are fill-blank only
    overwrite = {"Review_Status", "Confidence", "Summary_Method", "Retrieved_Date", "Reviewer_Notes"}
    return v, overwrite


# ---------------------------------------------------------------- run

def make_settings(wb, out_dir, ai=None, model=deepseek.DEFAULT_MODEL, budget=2.0, images=2,
                  download=True, log=print):
    """Settings for process(). Raises RuntimeError when the DeepSeek key is missing or rejected."""
    cfg = workbook.run_config(wb)
    opt = Settings()
    mode = (ai or str(cfg.get("AI_Mode", "EXCEPTIONS_ONLY"))).lower()
    opt.ai = "always" if mode in ("always", "all") else "off" if mode in ("off", "none", "no_ai") else "exceptions"
    opt.lib = workbook.prompt_library(wb)
    opt.max_chars = int(cfg.get("Max_Source_Excerpt_Chars") or 1200)
    opt.max_tokens = max(int(cfg.get("Max_Output_Tokens") or 0), AI_MIN_TOKENS)
    m = re.search(r"0?\.\d+", str(cfg.get("Review_Threshold", "")))
    opt.review_threshold = float(m.group()) if m else 0.70
    opt.images, opt.download = images, download
    opt.out_dir = out_dir
    opt.image_dir = os.path.join(out_dir, "images")
    opt.batch_size = int(cfg.get("Batch_Size") or 500)
    opt.specific = {s: workbook.specific_columns(wb[s]) for s in workbook.COMPONENTS if s in wb.sheetnames}
    opt.ds = None
    if opt.ai != "off":
        key = deepseek.load_key(HERE)
        if not key:
            raise RuntimeError("No DeepSeek key: put DEEPSEEK_API_KEY=sk-... in scraper\\.env, or turn AI off.")
        try:
            bal, cur = deepseek.balance(key)
        except deepseek.DeepSeekFatal as e:
            raise RuntimeError(str(e)) from e
        log(f"DeepSeek {model}: balance {bal:.2f} {cur}, run budget ${budget:.2f}, AI mode {opt.ai}")
        opt.ds = deepseek.DeepSeek(key, model, budget)
    return opt


def run_workbook(input_path, out=None, sheets=None, limit=None, ai=None, model=deepseek.DEFAULT_MODEL,
                 budget=2.0, images=2, download=True, workers=3, save_every=25,
                 log=print, progress=None, stop=None):
    """Scrape every unfinished row of a workbook into `out` (resumes `out` if it exists). Returns out."""
    out = out or os.path.splitext(input_path)[0] + "_scraped.xlsx"
    stop = stop or threading.Event()
    resume = os.path.exists(out)
    log(("Resuming " if resume else "Reading ") + (out if resume else input_path))
    wb = workbook.load(out if resume else input_path)
    for s in workbook.COMPONENTS:
        if s in wb.sheetnames:
            workbook.ensure_extra_columns(wb[s])
    opt = make_settings(wb, os.path.dirname(os.path.abspath(out)), ai, model, budget, images, download, log)

    sheets = [s for s in (sheets or workbook.COMPONENTS) if s in wb.sheetnames]
    limit = limit or opt.batch_size
    todo = []
    for s in sheets:
        for row, rec in workbook.rows(wb[s]):
            if str(rec.get("Review_Status") or "").upper() not in DONE_STATUSES and len(todo) < limit:
                todo.append((s, row, rec))
    workbook.set_config(wb, "Image_Count_Per_Record", images)
    if not todo:
        log("Nothing to do: every named row already has a Review_Status. Add rows or clear Review_Status.")
        wb.save(out)
        return out
    log(f"{len(todo)} record(s) to process in: {', '.join(sorted({t[0] for t in todo}))}")
    if progress:
        progress(0, len(todo), opt.ds.cost if opt.ds else 0.0)

    stats = {}
    cache = {}  # Duplicate_Check: same component + query → reuse the result, no new API calls
    lock = threading.Lock()

    def job(s, row, rec):
        if stop.is_set():
            return None
        key = (s, norm(build_queries(rec, s)[1][0]))
        with lock:
            hit = cache.get(key)
        if hit:
            values, ow = dict(hit[0]), hit[1]
            values["Reviewer_Notes"] = (values.get("Reviewer_Notes", "") + " Same search as another row.").strip()
            for k in [k for k in values if "Local_File" in k]:
                values.pop(k)
            return values, ow
        res = process(rec, s, row, opt)
        with lock:
            cache[key] = res
        return res

    done = 0
    try:
        with ThreadPoolExecutor(max_workers=max(1, workers)) as pool:
            futures = {pool.submit(job, s, row, rec): (s, row, rec) for s, row, rec in todo}
            for f in as_completed(futures):
                s, row, rec = futures[f]
                try:
                    res = f.result()
                except deepseek.DeepSeekFatal as e:
                    log(f"STOP: {e}")
                    stop.set()
                    continue
                except Exception as e:  # one bad record must not end the run
                    res = ({"Review_Status": "NEW", "Reviewer_Notes": f"Error, will retry next run: {e}"[:300]},
                           {"Review_Status", "Reviewer_Notes"})
                if res is None:
                    continue
                values, ow = res
                workbook.write(wb[s], row, values, overwrite=ow)
                st = stats.setdefault(s, {"ids": [], "n": 0, "ready": 0, "review": 0})
                st["n"] += 1
                st["ids"].append(str(rec.get("CEYSTEM_ID") or row))
                st["ready" if values.get("Review_Status") == "READY" else "review"] += 1
                done += 1
                cost = opt.ds.cost if opt.ds else 0.0
                log(f"[{done}/{len(todo)}] {s} {rec.get('CEYSTEM_ID') or row}: "
                    f"{rec.get('Name_EN') or rec.get('Name_SI') or rec.get('Name_TA')} -> "
                    f"{values.get('Review_Status')} {values.get('Confidence', '')}"
                    + (f" | AI ${cost:.4f}" if opt.ds else ""))
                if progress:
                    progress(done, len(todo), cost)
                if done % save_every == 0:
                    wb.save(out)
    finally:
        run_id = dt.datetime.now().strftime("RUN-%Y%m%d-%H%M%S")
        for s, st in stats.items():
            workbook.qa_log(wb, [run_id, TODAY, s, st["ids"][0], st["ids"][-1], st["n"], st["ready"], st["review"]])
        wb.save(out)
        log(f"Saved {out}")
        if opt.ds:
            log(f"DeepSeek: {opt.ds.calls} call(s), {opt.ds.input + opt.ds.cached:,} in / "
                f"{opt.ds.output:,} out tokens, about ${opt.ds.cost:.4f}")
    return out


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("input", help="CEYSTEM template workbook with records filled in")
    ap.add_argument("--out", help="output workbook (default: <input>_scraped.xlsx). Re-running resumes it.")
    ap.add_argument("--sheets", default=",".join(workbook.COMPONENTS), help="comma-separated component sheets")
    ap.add_argument("--limit", type=int, help="max records this run (default RUN_CONFIG Batch_Size)")
    ap.add_argument("--ai", choices=["always", "exceptions", "off"], help="default: RUN_CONFIG AI_Mode")
    ap.add_argument("--model", default=deepseek.DEFAULT_MODEL)
    ap.add_argument("--budget", type=float, default=2.0, help="stop when DeepSeek spend reaches this USD (default 2)")
    ap.add_argument("--images", type=int, default=2, choices=[0, 1, 2], help="images per record (default 2)")
    ap.add_argument("--no-download", action="store_true", help="save image URLs only, do not download files")
    ap.add_argument("--workers", type=int, default=3, help="parallel records (default 3; be kind to Wikimedia)")
    ap.add_argument("--save-every", type=int, default=25)
    args = ap.parse_args()
    for stream in (sys.stdout, sys.stderr):
        stream.reconfigure(encoding="utf-8", errors="replace")
    stop = threading.Event()
    signal.signal(signal.SIGINT, lambda *_: (print("\nStopping after the running records…"), stop.set()))
    try:
        run_workbook(args.input, args.out, [s.strip() for s in args.sheets.split(",") if s.strip()],
                     args.limit, args.ai, args.model, args.budget, args.images, not args.no_download,
                     args.workers, args.save_every, stop=stop)
    except RuntimeError as e:
        sys.exit(str(e))


if __name__ == "__main__":
    main()
