"""Read the lead fields from a TikTok XLSX export. The archive is never extracted."""
import json
import posixpath
import re
import resource
import signal
import sys
import xml.etree.ElementTree as ET
import zipfile

MAIN = "{http://schemas.openxmlformats.org/spreadsheetml/2006/main}"
REL = "{http://schemas.openxmlformats.org/officeDocument/2006/relationships}"
COLUMNS = {
    "lead_id": "lead_id", "form_id": "form_id", "ad_id": "ad_id",
    "adgroup_id": "adgroup_id", "campaign_id": "campaign_id", "ad account": "advertiser_id",
    "advertiser_id": "advertiser_id", "source": "source", "name": "name",
    "phone number": "phone", "campaign_name": "campaign_name",
    "adgroup_name": "adgroup_name", "ad_name": "ad_name",
}
REQUIRED = {"lead_id", "form_id", "source", "phone"}
IDS = {"lead_id", "form_id", "ad_id", "adgroup_id", "campaign_id", "advertiser_id"}
MAX_ROWS = 2000


class InvalidExport(ValueError):
    pass


def read_xml(archive, path, limit=8 * 1024 * 1024):
    if archive.getinfo(path).file_size > limit:
        raise InvalidExport("file_size")
    with archive.open(path) as member:
        data = member.read(limit + 1)
    if len(data) > limit:
        raise InvalidExport("file_size")
    text = data.decode("utf-8-sig")
    if "<!DOCTYPE" in text or "<!ENTITY" in text:
        raise InvalidExport("format")
    return ET.fromstring(text)


def read_text(item):
    return "".join(node.text or "" for node in item.iter(MAIN + "t"))


def cell_value(cell, shared):
    if cell.find(MAIN + "f") is not None:
        return None
    kind = cell.get("t", "n")
    node = cell.find(MAIN + "v")
    text = "" if node is None else node.text or ""
    if kind == "s":
        if not re.fullmatch(r"[0-9]{1,6}", text) or int(text) >= len(shared):
            raise InvalidExport("format")
        return shared[int(text)]
    if kind == "inlineStr":
        return read_text(cell)
    return text if kind in {"n", "str"} else None


def worksheet(archive):
    workbook = read_xml(archive, "xl/workbook.xml")
    sheets = workbook.findall(f"{MAIN}sheets/{MAIN}sheet")
    named = [sheet for sheet in sheets if sheet.get("name") == "lead_generation"]
    selected = named or sheets
    if len(selected) != 1:
        raise InvalidExport("sheet")
    sheet_id = selected[0].get(REL + "id")
    rels = read_xml(archive, "xl/_rels/workbook.xml.rels")
    for rel in rels:
        if rel.get("Id") != sheet_id or rel.get("TargetMode") == "External":
            continue
        target = rel.get("Target", "")
        path = posixpath.normpath(target.lstrip("/") if target.startswith("/") else "xl/" + target)
        if re.fullmatch(r"xl/worksheets/[A-Za-z0-9_-]+\.xml", path):
            return read_xml(archive, path)
    raise InvalidExport("sheet")


def read_export(path):
    with zipfile.ZipFile(path) as archive:
        sheet = worksheet(archive)
        shared = []
        if "xl/sharedStrings.xml" in archive.namelist():
            strings = read_xml(archive, "xl/sharedStrings.xml")
            shared = [read_text(item) for item in strings.findall(MAIN + "si")]
        headers = {}
        rows = []
        for row in sheet.findall(f"{MAIN}sheetData/{MAIN}row"):
            cells = {}
            row_number = row.get("r", "")
            if not re.fullmatch(r"[1-9][0-9]{0,6}", row_number):
                raise InvalidExport("format")
            for c in row.findall(MAIN + "c"):
                match = re.fullmatch(r"([A-Z]{1,3})[1-9][0-9]{0,6}", c.get("r", ""))
                if not match:
                    raise InvalidExport("format")
                col = match[1]
                if not headers or col in headers:
                    cells[col] = c
            if not headers:
                for col, cell in cells.items():
                    key = COLUMNS.get((cell_value(cell, shared) or "").strip().casefold())
                    if key is not None:
                        if key in headers.values():
                            raise InvalidExport("columns")
                        headers[col] = key
                if not REQUIRED.issubset(headers.values()):
                    raise InvalidExport("columns")
                continue
            values = {}
            for col, cell in cells.items():
                key = headers[col]
                value = cell_value(cell, shared)
                # Excel only guarantees 15 significant digits in numeric cells.
                if key in IDS and cell.get("t", "n") == "n" and value and not re.fullmatch(r"[0-9]{1,15}", value):
                    value = None
                if isinstance(value, str) and len(value) > 500:
                    value = None
                if value != "":
                    values[key] = value
            if values:
                rows.append({"row": int(row_number), "data": values})
                if len(rows) > MAX_ROWS:
                    raise InvalidExport("rows")
        if not headers:
            raise InvalidExport("columns")
        return rows


if __name__ == "__main__":
    resource.setrlimit(resource.RLIMIT_CPU, (4, 4))
    signal.alarm(12)
    try:
        result = {"rows": read_export(sys.argv[1])}
    except InvalidExport as error:
        result = {"error": str(error)}
    except (OSError, KeyError, ValueError, RuntimeError, NotImplementedError, ET.ParseError, zipfile.BadZipFile):
        result = {"error": "format"}
    print(json.dumps(result, ensure_ascii=False))
