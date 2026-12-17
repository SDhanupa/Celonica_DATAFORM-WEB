"""Read and write the CEYSTEM 97,000 Component scraper template (.xlsx)."""
import copy

import openpyxl

COMPONENTS = ["Location", "Person", "Organisation", "Goods", "Services",
              "Knowledge", "Process", "Time", "Management"]
HEADER_ROW = 3
FIRST_DATA_ROW = 4
LAST_COMMON_COLUMN = "Reviewer_Notes"  # columns after it are component specific

# The template has one image; these columns hold the second image and the downloaded files.
EXTRA_COLUMNS = ["Image_2_URL", "Image_2_Page_URL", "Image_2_Creator", "Image_2_Licence",
                 "Image_2_Attribution", "Image_Local_File", "Image_2_Local_File"]


def load(path):
    return openpyxl.load_workbook(path)


def headers(ws):
    return {str(c.value).strip(): c.column for c in ws[HEADER_ROW] if c.value}


def specific_columns(ws):
    """Component-specific column names (after Reviewer_Notes, before our extra columns)."""
    names = [str(c.value).strip() for c in ws[HEADER_ROW] if c.value]
    if LAST_COMMON_COLUMN not in names:
        return []
    rest = names[names.index(LAST_COMMON_COLUMN) + 1:]
    return [n for n in rest if n not in EXTRA_COLUMNS]


def ensure_extra_columns(ws):
    cols = headers(ws)
    last = max(cols.values())
    style_from = ws.cell(HEADER_ROW, last)
    for name in EXTRA_COLUMNS:
        if name in cols:
            continue
        last += 1
        cell = ws.cell(HEADER_ROW, last, name)
        cell.font = copy.copy(style_from.font)
        cell.fill = copy.copy(style_from.fill)
        cell.alignment = copy.copy(style_from.alignment)
        cell.border = copy.copy(style_from.border)
        ws.column_dimensions[cell.column_letter].width = 30
    if ws.auto_filter.ref:
        ws.auto_filter.ref = f"A{HEADER_ROW}:{ws.cell(HEADER_ROW, last).column_letter}{HEADER_ROW}"


def rows(ws):
    """Yield (row_number, {header: value}) for every data row that has a name."""
    cols = headers(ws)
    for r in range(FIRST_DATA_ROW, ws.max_row + 1):
        rec = {name: ws.cell(r, c).value for name, c in cols.items()}
        if any(rec.get(k) for k in ("Name_EN", "Name_SI", "Name_TA")):
            yield r, rec


def write(ws, row, values, overwrite=()):
    """Fill only blank cells (existing IDs, codes and data stay), except names in `overwrite`."""
    cols = headers(ws)
    for name, value in values.items():
        if name not in cols or value in (None, "", []):
            continue
        cell = ws.cell(row, cols[name])
        if cell.value in (None, "") or name in overwrite:
            cell.value = "; ".join(map(str, value)) if isinstance(value, list) else value


def run_config(wb):
    cfg = {}
    if "RUN_CONFIG" in wb.sheetnames:
        for r in wb["RUN_CONFIG"].iter_rows(min_row=4, values_only=True):
            if r and r[0]:
                cfg[str(r[0]).strip()] = r[1]
    return cfg


def set_config(wb, setting, value):
    if "RUN_CONFIG" not in wb.sheetnames:
        return
    ws = wb["RUN_CONFIG"]
    for r in range(4, ws.max_row + 1):
        if ws.cell(r, 1).value == setting:
            ws.cell(r, 2).value = value
            return


def prompt_library(wb):
    lib = {}
    if "PROMPT_LIBRARY" in wb.sheetnames:
        for r in wb["PROMPT_LIBRARY"].iter_rows(min_row=4, values_only=True):
            if r and r[0] and r[1]:
                lib[str(r[0]).strip()] = {"prompt": r[1], "max_chars": int(r[3] or 1200)}
    return lib


def qa_log(wb, values):
    if "QA_LOG" not in wb.sheetnames:
        return
    ws = wb["QA_LOG"]
    r = FIRST_DATA_ROW
    while ws.cell(r, 1).value not in (None, ""):
        r += 1
    for i, v in enumerate(values, start=1):
        ws.cell(r, i, v)
