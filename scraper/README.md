# CEYSTEM low-cost component scraper

Fills the **CEYSTEM 97,000 Component Low Cost Scraper Template** workbook: for
every row with a name it finds a source, writes a short description and key
facts, and finds **2 images**, with their licence and attribution. It works for
all nine component sheets: Location, Person, Organisation, Goods, Services,
Knowledge, Process, Time and Management.

## How it keeps the cost low

1. **Free sources first.** It tries the Wikipedia article with the exact name
   (redirects are followed), then a Wikipedia search with name + geography +
   "Sri Lanka".
2. **Rules before AI.** The description is the article's lead text, cut to the
   word target at a sentence end. Key facts are short sentences from the article.
3. **DeepSeek only for exceptions** (`AI_Mode = EXCEPTIONS_ONLY` in RUN_CONFIG).
   It runs when the match score is below 0.70, the text is too short, or there
   are fewer than 3 facts. It gets only the record name, its codes and a
   1,200-character excerpt. It also checks that the source is the same
   place or thing. Thinking is off and the model is `deepseek-flash`, about
   **$0.0007 per AI row**.
4. **Images**: the article's lead image (only if it is on Wikimedia Commons),
   then a Commons search, then Openverse. Each has URL, page, creator, licence
   and attribution. Files go to `output\images\<Component>\<CEYSTEM_ID>_1.jpg` and `_2`.
5. **Duplicate check**: rows with the same component and search reuse the
   first result without new API calls.

## Run

```bat
cd E:\Ceylonica_Projects\ceylonica_Location\scraper
python -m pip install -r requirements.txt
python ceystem_scraper.py "output\CEYSTEM_template.xlsx" --sheets Location --limit 20
```

Or double-click `run.bat` and drag the workbook onto it.

### Web page on this computer

```bat
python web.py
```

This opens http://127.0.0.1:8790. Use the **One record** tab to type a name and district and see the
description, facts and 2 images. Use the **Excel file** tab to upload a filled template, follow
the progress and download the result. The page works on this computer only. To give the scraper to
other people, use the Ceylonica Chrome extension (the **Low-cost** button). It runs the same rules.

The result is written to `<input>_scraped.xlsx`. **Running the same command
again resumes it**: rows that already have a Review_Status of READY,
NEEDS_REVIEW, VERIFIED or REJECTED are skipped. A row that had an error is set
to NEW and is retried. Ctrl+C stops the run cleanly and saves it.

| Option | Default | Use |
|---|---|---|
| `--sheets` | all nine | e.g. `Location,Organisation` |
| `--limit` | RUN_CONFIG Batch_Size (500) | records per run |
| `--ai always / exceptions / off` | RUN_CONFIG AI_Mode | `always` also fills the component columns (Place_Type, Physical_Features…) for every row |
| `--budget` | 2.00 | stop when this run's DeepSeek spend reaches this many USD |
| `--images 0/1/2` | 2 | images per record |
| `--no-download` | off | keep image URLs only, do not download the files |
| `--workers` | 3 | rows in parallel (keep it low for Wikimedia) |
| `--out` | `<input>_scraped.xlsx` | output file |

## What is written

- Existing cells are **never overwritten**: CEYSTEM_ID, codes and data you
  entered stay the same. Only blank cells are filled. The status columns are the
  exception (Confidence, Review_Status, Summary_Method, Retrieved_Date,
  Reviewer_Notes): they are updated on each run.
- New columns at the end of each sheet: `Image_2_URL`, `Image_2_Page_URL`,
  `Image_2_Creator`, `Image_2_Licence`, `Image_2_Attribution`,
  `Image_Local_File`, `Image_2_Local_File`. RUN_CONFIG `Image_Count_Per_Record`
  is set to 2.
- Location: Latitude and Longitude come **only** from the matched article's
  coordinates, and only when the match score is 0.70 or more. They are never
  guessed.
- Review_Status: `READY` (score ≥ 0.70) or `NEEDS_REVIEW`. If no source is
  found, Summary_Method is `NOT_CREATED`: add an official source by hand.
- One QA_LOG row is added per component for each run.

**Check every image licence before you publish it.** A found image is not
automatically reusable, and CC BY-ND images must not be edited.

## Key

The DeepSeek key is read from `DEEPSEEK_API_KEY` or from `scraper\.env`
(git-ignored; see `.env.example`). `--ai off` needs no key.

## Limits

Small villages and GN divisions often have no Wikipedia article. Those rows
come out `NOT_CREATED / NEEDS_REVIEW`. The images for them are found by name
only, so they may show another place.
