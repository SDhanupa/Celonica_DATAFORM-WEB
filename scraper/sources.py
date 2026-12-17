"""Free web sources: Wikipedia text, Wikimedia Commons and Openverse images.

Standard library only. Every request carries a descriptive User-Agent and
waits on HTTP 429 (Retry-After) as the template's SOURCE_REGISTRY asks.
"""
import html
import json
import re
import time
import urllib.error
import urllib.parse
import urllib.request

USER_AGENT = "CeystemLowCostScraper/1.0 (CEYSTEM research data tool; python-urllib)"
WIKI_API = "https://en.wikipedia.org/w/api.php"
COMMONS_API = "https://commons.wikimedia.org/w/api.php"
OPENVERSE_API = "https://api.openverse.org/v1/images/"
IMAGE_WIDTH = 1024  # thumbnail width asked from Commons: enough for a data card


class SourceError(Exception):
    pass


def get_json(url, params=None, tries=4):
    if params:
        url = url + "?" + urllib.parse.urlencode(params)
    req = urllib.request.Request(url, headers={"User-Agent": USER_AGENT, "Accept": "application/json"})
    for attempt in range(tries):
        try:
            with urllib.request.urlopen(req, timeout=25) as res:
                return json.loads(res.read().decode("utf-8"))
        except urllib.error.HTTPError as e:
            if e.code in (429, 500, 502, 503, 504) and attempt < tries - 1:
                wait = e.headers.get("Retry-After")
                time.sleep(int(wait) if wait and wait.isdigit() else 3 * (attempt + 1) ** 2)
                continue
            raise SourceError(f"HTTP {e.code} from {url.split('?')[0]}") from e
        except (urllib.error.URLError, TimeoutError) as e:
            if attempt < tries - 1:
                time.sleep(3 * (attempt + 1))
                continue
            raise SourceError(f"Network error: {e}") from e
    raise SourceError("Request failed")


def download(url, path):
    req = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})
    for attempt in range(3):
        try:
            with urllib.request.urlopen(req, timeout=40) as res, open(path, "wb") as f:
                f.write(res.read())
            return True
        except urllib.error.HTTPError as e:
            if e.code == 429 and attempt < 2:
                time.sleep(5 * (attempt + 1))
                continue
            return False
        except (urllib.error.URLError, TimeoutError, OSError):
            if attempt < 2:
                time.sleep(3)
                continue
            return False
    return False


def strip_html(text):
    return html.unescape(re.sub(r"<[^>]+>", "", text or "")).strip()


# ---------------------------------------------------------------- Wikipedia

def wikipedia_search(query, limit=5):
    data = get_json(WIKI_API, {
        "action": "query", "list": "search", "srsearch": query, "srlimit": limit,
        "format": "json", "formatversion": 2,
    })
    return [h["title"] for h in data.get("query", {}).get("search", [])]


def wikipedia_page(title):
    """Plain text, URL, lead image file, coordinates and disambiguation flag."""
    data = get_json(WIKI_API, {
        "action": "query", "titles": title, "redirects": 1, "format": "json", "formatversion": 2,
        "prop": "extracts|pageimages|coordinates|info|pageprops",
        "explaintext": 1, "exsectionformat": "wiki", "inprop": "url", "piprop": "name",
        "ppprop": "disambiguation|wikibase_item",
    })
    pages = data.get("query", {}).get("pages", [])
    if not pages or pages[0].get("missing"):
        return None
    p = pages[0]
    text = p.get("extract") or ""
    intro = text.split("\n==", 1)[0].strip()
    coords = (p.get("coordinates") or [{}])[0]
    return {
        "title": p.get("title", title),
        "url": p.get("fullurl", ""),
        "intro": intro,
        "text": re.sub(r"\n=+ ?([^=\n]+?) ?=+\n", r"\n\1: ", text).strip(),
        "image_file": p.get("pageimage"),
        "lat": coords.get("lat"),
        "lon": coords.get("lon"),
        "disambiguation": "disambiguation" in (p.get("pageprops") or {}),
        "wikidata": (p.get("pageprops") or {}).get("wikibase_item"),
    }


# ---------------------------------------------------------------- Images

def _commons_info(page):
    info = (page.get("imageinfo") or [{}])[0]
    if not info.get("mime", "").startswith(("image/jpeg", "image/png", "image/webp")):
        return None
    meta = info.get("extmetadata") or {}
    val = lambda k: strip_html((meta.get(k) or {}).get("value", ""))
    creator = val("Artist") or val("Credit")
    licence = val("LicenseShortName") or val("License")
    title = page.get("title", "")
    attribution = val("Attribution") or ", ".join(x for x in [
        f'"{title.replace("File:", "")}"', f"by {creator}" if creator else "", licence, "via Wikimedia Commons"] if x)
    return {
        "url": info.get("thumburl") or info.get("url"),
        "page_url": info.get("descriptionurl", ""),
        "creator": creator[:300],
        "licence": licence,
        "attribution": attribution[:500],
        "source": "WIKIMEDIA",
    }


def commons_file(file_name):
    data = get_json(COMMONS_API, {
        "action": "query", "titles": "File:" + file_name, "prop": "imageinfo",
        "iiprop": "url|mime|extmetadata", "iiurlwidth": IMAGE_WIDTH,
        "format": "json", "formatversion": 2,
    })
    pages = data.get("query", {}).get("pages", [])
    return _commons_info(pages[0]) if pages and not pages[0].get("missing") else None


def commons_search(query, limit=4):
    data = get_json(COMMONS_API, {
        "action": "query", "generator": "search", "gsrsearch": query + " filetype:bitmap",
        "gsrnamespace": 6, "gsrlimit": limit, "prop": "imageinfo",
        "iiprop": "url|mime|extmetadata", "iiurlwidth": IMAGE_WIDTH,
        "format": "json", "formatversion": 2,
    })
    pages = sorted(data.get("query", {}).get("pages", []), key=lambda p: p.get("index", 99))
    return [i for i in (_commons_info(p) for p in pages) if i]


def openverse_search(query, limit=4):
    data = get_json(OPENVERSE_API, {"q": query, "page_size": limit, "mature": "false",
                                       "extension": "jpg,jpeg,png,webp"})
    out = []
    for r in data.get("results", []):
        licence = " ".join(x for x in ["CC" if r.get("license") not in ("pdm", "cc0") else "",
                                       (r.get("license") or "").upper(), r.get("license_version") or ""] if x)
        out.append({
            "url": r.get("url"), "page_url": r.get("foreign_landing_url", ""),
            "creator": (r.get("creator") or "")[:300], "licence": licence.strip(),
            "attribution": (r.get("attribution") or "")[:500], "source": "OPENVERSE",
        })
    return [o for o in out if o["url"] and not o["url"].lower().endswith((".svg", ".gif", ".tif", ".tiff"))]


def find_images(query, lead_file=None, count=2):
    """Up to `count` distinct images: the Wikipedia lead image first, then Commons, then Openverse."""
    found, seen = [], set()

    def add(items):
        for it in items:
            key = it["page_url"] or it["url"]
            if it["url"] and key not in seen and len(found) < count:
                seen.add(key)
                found.append(it)

    try:
        if lead_file:
            add([i for i in [commons_file(lead_file)] if i])
        if len(found) < count:
            add(commons_search(query, limit=count + 3))
        if len(found) < count:
            add(openverse_search(query, limit=count + 3))
    except SourceError:
        pass  # images are optional: keep what was found
    return found
