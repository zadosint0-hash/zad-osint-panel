import json
import os
import re
import sqlite3
import tempfile
import time
from typing import Any, Dict, List, Optional
from urllib.parse import unquote, urlparse

import requests
from fastapi import FastAPI, Request
from fastapi.middleware.cors import CORSMiddleware
from fastapi.responses import JSONResponse

# ============================================================================
# CONFIG (Environment Variables)
# ============================================================================
API_KEY = os.getenv("API_KEY", "mafia").strip()
DEVELOPER_TAG = os.getenv("DEVELOPER_TAG", "SN X MAFIA X H4X").strip()
SQL_ENGINE_TYPE = os.getenv("SQL_ENGINE_TYPE", "paired-sqlite-db").strip()

KEEP_512MB_FREE = os.getenv("KEEP_512MB_FREE", "1").strip() == "1"
SQL_MAX_DB_MB = float(os.getenv("SQL_MAX_DB_MB", "350"))
MIN_FREE_GB_FOR_DOWNLOAD = float(os.getenv("MIN_FREE_GB_FOR_DOWNLOAD", "100"))

HF_REPO_ID = os.getenv("HF_REPO_ID", "Sunnykajaubs/Inddatainonefile-bucket").strip()
HF_REPO_TYPE = os.getenv("HF_REPO_TYPE", "datasets").strip()  # datasets | models | spaces
HF_REVISION = os.getenv("HF_REVISION", "main").strip()
HF_TOKEN = os.getenv("HF_TOKEN", "").strip()

SQL_TABLE_NAME = os.getenv("SQL_TABLE_NAME", "records").strip()
SQL_NUMBER_COLS = [
    c.strip()
    for c in os.getenv("SQL_NUMBER_COLS", "mobile,number,phone").split(",")
    if c.strip()
]

BOT_PARQUET_FILES: List[str] = []
BOT_DB_FILES: List[str] = []

_CACHE: Dict[str, Any] = {"ts": 0.0, "data": {"parquet": [], "db": []}}
CACHE_TTL_SEC = 60.0

app = FastAPI(title="ZAD OSINT Auto SQL API", version="3.1.0")
app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_methods=["*"],
    allow_headers=["*"],
)


# ============================================================================
# HELPERS
# ============================================================================
def clean_num(raw: Optional[str]) -> str:
    if not raw:
        return ""
    digits = re.sub(r"\D+", "", str(raw))
    if not digits:
        return ""
    if len(digits) == 12 and digits.startswith("91"):
        digits = digits[2:]
    elif len(digits) == 11 and digits.startswith("0"):
        digits = digits[1:]
    return digits


def get_disk_info(path: str = "/tmp") -> Dict[str, float]:
    try:
        st = os.statvfs(path)
        free_bytes = st.f_bavail * st.f_frsize
        total_bytes = st.f_blocks * st.f_frsize
        gb = 1024 ** 3
        mb = 1024 ** 2
        return {
            "free_gb": round(free_bytes / gb, 2),
            "total_gb": round(total_bytes / gb, 2),
            "free_mb": round(free_bytes / mb, 2),
            "total_mb": round(total_bytes / mb, 2),
        }
    except Exception:
        return {"free_gb": 0.0, "total_gb": 0.0, "free_mb": 0.0, "total_mb": 0.0}


def extract_key(request: Request, body_data: Optional[Dict[str, Any]] = None) -> str:
    q_key = request.query_params.get("key")
    if q_key:
        return q_key.strip()

    for hdr in ("x-api-key", "key"):
        h_val = request.headers.get(hdr)
        if h_val:
            return h_val.strip()

    if body_data and isinstance(body_data.get("key"), str) and body_data["key"].strip():
        return body_data["key"].strip()

    raw_query = str(request.url.query or "")
    normalized = raw_query.replace("?", "&")
    for part in normalized.split("&"):
        part = part.strip()
        if not part:
            continue
        if part.startswith("key-"):
            return part[4:].strip()
        if part.startswith("key="):
            return unquote(part[4:]).strip()
    return ""


def extract_number(request: Request, body_data: Optional[Dict[str, Any]] = None) -> str:
    for param in ("number", "mobile", "num", "q"):
        val = request.query_params.get(param)
        if val:
            c = clean_num(val)
            if c:
                return c

    if body_data:
        for param in ("number", "mobile", "num"):
            if body_data.get(param):
                c = clean_num(str(body_data[param]))
                if c:
                    return c

    path = request.url.path or ""
    m = re.search(r"num=([0-9+\-\s]+)", path, re.IGNORECASE)
    if m:
        c = clean_num(m.group(1))
        if c:
            return c

    raw_query = str(request.url.query or "")
    normalized = raw_query.replace("?", "&")
    for part in normalized.split("&"):
        val = part.split("=", 1)[1] if "=" in part else part
        c = clean_num(unquote(val))
        if len(c) >= 10:
            return c

    m2 = re.search(r"num=([0-9+\-\s]+)", normalized, re.IGNORECASE)
    if m2:
        c = clean_num(m2.group(1))
        if c:
            return c

    return ""


def build_hf_resolve_url(repo_id: str, repo_type: str, rev: str, file_path: str) -> str:
    clean_p = file_path.lstrip("/")
    if repo_type == "datasets":
        return f"https://huggingface.co/datasets/{repo_id}/resolve/{rev}/{clean_p}"
    if repo_type == "spaces":
        return f"https://huggingface.co/spaces/{repo_id}/resolve/{rev}/{clean_p}"
    return f"https://huggingface.co/{repo_id}/resolve/{rev}/{clean_p}"


def natural_sort(urls: List[str], pattern: str) -> List[str]:
    def key_fn(u: str):
        name = os.path.basename(urlparse(u).path or u)
        m = re.search(pattern, name, re.IGNORECASE)
        idx = int(m.group(1)) if m else 10**9
        return (idx, u)

    return sorted(list(dict.fromkeys(urls)), key=key_fn)


def auto_detect_hf_assets() -> Dict[str, List[str]]:
    now = time.time()
    if _CACHE["data"] and (now - float(_CACHE["ts"])) < CACHE_TTL_SEC:
        return _CACHE["data"]

    parquet_found = list(BOT_PARQUET_FILES)
    db_found = list(BOT_DB_FILES)

    headers = {"User-Agent": "ZAD-OSINT-AutoSQL/3.1"}
    if HF_TOKEN:
        headers["Authorization"] = f"Bearer {HF_TOKEN}"

    if HF_REPO_TYPE == "datasets":
        api_url = f"https://huggingface.co/api/datasets/{HF_REPO_ID}/tree/{HF_REVISION}?recursive=1"
    elif HF_REPO_TYPE == "spaces":
        api_url = f"https://huggingface.co/api/spaces/{HF_REPO_ID}/tree/{HF_REVISION}?recursive=1"
    else:
        api_url = f"https://huggingface.co/api/models/{HF_REPO_ID}/tree/{HF_REVISION}?recursive=1"

    try:
        resp = requests.get(api_url, headers=headers, timeout=10)
        if resp.status_code == 200:
            items = resp.json()
            if isinstance(items, list):
                for entry in items:
                    p = str((entry or {}).get("path") or "").strip()
                    if not p:
                        continue
                    if re.search(r"(^|/)data\d*\.parquet$", p, re.IGNORECASE):
                        parquet_found.append(build_hf_resolve_url(HF_REPO_ID, HF_REPO_TYPE, HF_REVISION, p))
                        db_path = re.sub(r"\.parquet$", ".db", p, flags=re.IGNORECASE)
                        db_found.append(build_hf_resolve_url(HF_REPO_ID, HF_REPO_TYPE, HF_REVISION, db_path))
                    elif re.search(r"(^|/)data\d*\.db$", p, re.IGNORECASE):
                        db_found.append(build_hf_resolve_url(HF_REPO_ID, HF_REPO_TYPE, HF_REVISION, p))
    except Exception:
        pass

    sorted_parquet = natural_sort(parquet_found, r"data(\d+)\.parquet")
    sorted_db = natural_sort(db_found, r"data(\d+)\.db")

    result = {"parquet": sorted_parquet, "db": sorted_db}
    if sorted_parquet or sorted_db:
        _CACHE["ts"] = now
        _CACHE["data"] = result
    return result


def pair_datasets(parquet_urls: List[str], db_urls: List[str]) -> List[Dict[str, str]]:
    db_map: Dict[str, str] = {}
    for d_url in db_urls:
        base = os.path.basename(urlparse(d_url).path or d_url).lower()
        key = re.sub(r"\.db$", "", base)
        db_map[key] = d_url

    pairs: List[Dict[str, str]] = []
    for p_url in parquet_urls:
        base = os.path.basename(urlparse(p_url).path or p_url).lower()
        key = re.sub(r"\.parquet$", "", base)
        inferred_db = re.sub(r"\.parquet(\?.*)?$", r".db\1", p_url, flags=re.IGNORECASE)
        pairs.append({
            "dataset": key,
            "parquet_url": p_url,
            "db_url": db_map.get(key, inferred_db),
        })
    return pairs


def query_single_db_url(db_url: str, number: str) -> List[Dict[str, Any]]:
    tmp_path: Optional[str] = None
    headers = {"User-Agent": "ZAD-OSINT-AutoSQL/3.1"}
    if HF_TOKEN:
        headers["Authorization"] = f"Bearer {HF_TOKEN}"

    try:
        if KEEP_512MB_FREE:
            d_info = get_disk_info("/tmp")
            if d_info["free_mb"] < 60:
                return []

        r = requests.get(db_url, headers=headers, stream=True, timeout=20)
        if r.status_code != 200:
            return []

        written_bytes = 0
        max_bytes = int(SQL_MAX_DB_MB * 1024 * 1024)

        with tempfile.NamedTemporaryFile(suffix=".db", dir="/tmp", delete=False) as tf:
            tmp_path = tf.name
            for chunk in r.iter_content(chunk_size=65536):
                if not chunk:
                    continue
                written_bytes += len(chunk)
                if KEEP_512MB_FREE and written_bytes > max_bytes:
                    return []
                tf.write(chunk)

        conn = sqlite3.connect(f"file:{tmp_path}?mode=ro", uri=True)
        conn.row_factory = sqlite3.Row
        cur = conn.cursor()

        table_name = SQL_TABLE_NAME
        cur.execute("SELECT name FROM sqlite_master WHERE type='table' AND name=?", (table_name,))
        if not cur.fetchone():
            cur.execute("SELECT name FROM sqlite_master WHERE type='table' LIMIT 1")
            row_t = cur.fetchone()
            table_name = row_t["name"] if row_t else ""

        if not table_name:
            conn.close()
            return []

        cur.execute(f'PRAGMA table_info("{table_name}")')
        cols = [str(r_info["name"]) for r_info in cur.fetchall()]
        if not cols:
            conn.close()
            return []

        candidate_cols = [c for c in SQL_NUMBER_COLS if c in cols]
        if not candidate_cols:
            candidate_cols = [c for c in cols if any(k in c.lower() for k in ("mob", "num", "phone", "tel"))]
        if not candidate_cols:
            candidate_cols = [cols[0]]

        where_parts = [f'CAST("{col}" AS TEXT) = ?' for col in candidate_cols]
        sql_q = f'SELECT * FROM "{table_name}" WHERE ' + " OR ".join(where_parts)
        params = tuple(number for _ in candidate_cols)

        cur.execute(sql_q, params)
        raw_rows = [dict(x) for x in cur.fetchall()]
        conn.close()

        clean_rows: List[Dict[str, Any]] = []
        for item in raw_rows:
            merged: Dict[str, Any] = {}
            if "raw_json" in item and item["raw_json"]:
                try:
                    parsed_json = json.loads(item["raw_json"])
                    if isinstance(parsed_json, dict):
                        merged.update(parsed_json)
                except Exception:
                    pass
            for k, v in item.items():
                if k != "raw_json" and k not in merged:
                    merged[k] = v
            clean_rows.append(merged)

        return clean_rows
    except Exception:
        return []
    finally:
        if tmp_path and os.path.exists(tmp_path):
            try:
                os.remove(tmp_path)
            except OSError:
                pass


# ============================================================================
# ROUTES
# ============================================================================
@app.get("/")
@app.get("/health")
async def health():
    assets = auto_detect_hf_assets()
    pairs = pair_datasets(assets["parquet"], assets["db"])
    return {
        "status": True,
        "mode": "single-file-auto-hf-sql-engine",
        "version": "3.1.0",
        "developer": DEVELOPER_TAG,
        "engine": SQL_ENGINE_TYPE,
        "keep_512mb_free": KEEP_512MB_FREE,
        "sql_max_db_mb": SQL_MAX_DB_MB,
        "hf_repo": HF_REPO_ID,
        "detected_parquet_count": len(assets["parquet"]),
        "detected_db_count": len(assets["db"]),
        "detected_parquet_files": assets["parquet"],
        "detected_db_files": assets["db"],
        "paired_datasets": pairs,
        "disk": get_disk_info("/tmp"),
        "min_free_gb_for_download": MIN_FREE_GB_FOR_DOWNLOAD,
    }


@app.api_route("/api/num", methods=["GET", "POST"])
@app.api_route("/lookup", methods=["GET", "POST"])
@app.api_route("/{full_path:path}", methods=["GET", "POST"])
async def lookup_handler(request: Request, full_path: str = ""):
    path_l = (request.url.path or "").lower()
    if "num" not in path_l and "lookup" not in path_l:
        return JSONResponse(
            status_code=404,
            content={
                "status": False,
                "success": False,
                "developer": DEVELOPER_TAG,
                "error": "Endpoint not found. Use /health or /api/num?number=...&key=mafia",
                "data": [],
            },
        )

    body_data: Optional[Dict[str, Any]] = None
    if request.method == "POST":
        try:
            parsed = await request.json()
            if isinstance(parsed, dict):
                body_data = parsed
        except Exception:
            body_data = None

    key_val = extract_key(request, body_data)
    if key_val != API_KEY:
        return JSONResponse(
            status_code=401,
            content={
                "status": False,
                "success": False,
                "developer": DEVELOPER_TAG,
                "error": "Invalid API key",
                "data": [],
            },
        )

    num_val = extract_number(request, body_data)
    if not num_val:
        return JSONResponse(
            status_code=400,
            content={
                "status": False,
                "success": False,
                "developer": DEVELOPER_TAG,
                "error": "Valid number required",
                "data": [],
            },
        )

    assets = auto_detect_hf_assets()
    pairs = pair_datasets(assets["parquet"], assets["db"])

    if not pairs:
        return JSONResponse(
            status_code=404,
            content={
                "status": True,
                "success": False,
                "developer": DEVELOPER_TAG,
                "number": num_val,
                "engine": SQL_ENGINE_TYPE,
                "detected_parquet_count": 0,
                "detected_db_count": 0,
                "count": 0,
                "data": [],
                "message": "No data*.parquet / data*.db files detected yet",
            },
        )

    matches: List[Dict[str, Any]] = []
    searched_dbs = 0

    for item in pairs:
        db_url = item.get("db_url") or ""
        if not db_url:
            continue
        searched_dbs += 1
        found = query_single_db_url(db_url, num_val)
        if found:
            for row in found:
                row_copy = dict(row)
                row_copy.setdefault("_dataset", item.get("dataset"))
                matches.append(row_copy)

    return {
        "status": True,
        "success": len(matches) > 0,
        "developer": DEVELOPER_TAG,
        "number": num_val,
        "engine": SQL_ENGINE_TYPE,
        "keep_512mb_free": KEEP_512MB_FREE,
        "detected_parquet_count": len(assets["parquet"]),
        "detected_db_count": len(assets["db"]),
        "searched_dbs": searched_dbs,
        "count": len(matches),
        "data": matches,
    }
