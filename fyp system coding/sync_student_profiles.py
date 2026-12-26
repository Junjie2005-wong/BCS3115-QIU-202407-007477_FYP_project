#!/usr/bin/env python3
"""
Sync student belt grades (belt_level) and phone numbers (phone) from the
project dataset workbooks into MySQL `students`.

Sources scanned in recency priority order (most recent 2026 data wins):
  1. competirion record.xlsx (PITC 2026 FRIDAY, SATURDAY, SUNDAY)
  2. share_file3.xlsx (2026 -> 2025 -> 2024 150!! -> 2023 POWER! -> PAST -> 2022 -> Sheet1 -> online -> new online class)
  3. share_file.xlsx (2026 -> 2025 -> 2024 MENGLEMBU)

Safety guarantees:
  - Maps all ITF Gup/Dan grades to the exact BELT_LEVELS constants in config.php.
  - Rejects IC numbers (YYMMDD-XX-XXXX), Excel dates, and fee amounts from phone/grade fields.
  - Preserves higher manually recorded belt ranks and existing non-empty phone numbers
    unless --overwrite is explicitly passed.
  - Dry-run by default; pass --apply to commit changes to MySQL.
"""

import argparse
import os
import random
import re
import sys
from datetime import date, datetime
from pathlib import Path

import mysql.connector
from openpyxl import load_workbook


DEFAULT_DATASET_DIR = Path(__file__).resolve().parent.parent / "dataset"

# Verified spelling aliases between club rosters / competition sheets and 500_student_dataset.xlsx
NAME_ALIASES = {
    "H'NG CHENG FU": "HENG CHENG FU",
    "LOH MEI QI": "LUO MEI QI",
    "KOH SHUN QING": "KOK SHUN QING",
    "JACKSON YEE JHOU FENG": "YEE JHOU FENG",
    "FANG YONG HAN": "FONG YONG HAN",
    "LEE EN WEY": "LEE EN WAY",
    "LEONG JIA CHANG": "LEONG JIA CHENG",
    "CHIRISTOPHER CHEAH ZHUO HENG": "CHRISTOPHER CHEAH ZHUO HENG",
    "OLIVA WONG WING YAN": "OLIVIA WONG WING YAN",
    "VISHNNUMAYA A/L LOGANATHAN": "VISHNUMAYA A/L LOGANATHAN",
    "VISNNUMAYA A/L LOGANATHAN": "VISHNUMAYA A/L LOGANATHAN",
    "KARTHIKEYEN A/L SARADANA KUMAR": "KARTHIKEYEN A/L SARAVANA KUMAR",
}

BELT_LEVELS = [
    "White Belt (10th Gup)",
    "Yellow Tip (9th Gup)",
    "Yellow Belt (8th Gup)",
    "Green Tip (7th Gup)",
    "Green Belt (6th Gup)",
    "Blue Tip (5th Gup)",
    "Blue Belt (4th Gup)",
    "Red Tip (3rd Gup)",
    "Red Belt (2nd Gup)",
    "Black Tip (1st Gup)",
    "Black Belt (1st Dan)",
    "Black Belt (2nd Dan)",
    "Black Belt (3rd Dan)",
    "Black Belt (4th Dan)",
    "Black Belt (5th Dan)",
    "Black Belt (6th Dan)",
    "Black Belt (7th Dan)",
    "Black Belt (8th Dan)",
    "Black Belt (9th Dan)",
]

BELT_RANK = {label: idx for idx, label in enumerate(BELT_LEVELS, start=1)}

GRADE_TO_BELT_LEVEL = {
    "10TH GUP": "White Belt (10th Gup)",
    "9TH GUP": "Yellow Tip (9th Gup)",
    "8TH GUP": "Yellow Belt (8th Gup)",
    "7TH GUP": "Green Tip (7th Gup)",
    "6TH GUP": "Green Belt (6th Gup)",
    "5TH GUP": "Blue Tip (5th Gup)",
    "4TH GUP": "Blue Belt (4th Gup)",
    "3RD GUP": "Red Tip (3rd Gup)",
    "2ND GUP": "Red Belt (2nd Gup)",
    "1ST GUP": "Black Tip (1st Gup)",
    "1ST DAN": "Black Belt (1st Dan)",
    "2ND DAN": "Black Belt (2nd Dan)",
    "3RD DAN": "Black Belt (3rd Dan)",
    "4TH DAN": "Black Belt (4th Dan)",
    "5TH DAN": "Black Belt (5th Dan)",
    "6TH DAN": "Black Belt (6th Dan)",
    "7TH DAN": "Black Belt (7th Dan)",
    "8TH DAN": "Black Belt (8th Dan)",
    "9TH DAN": "Black Belt (9th Dan)",
}

# Ordered by recency (newest 2026 records take precedence)
DEFAULT_SOURCES = [
    ("competirion record.xlsx", ["PITC 2026 FRIDAY", "PITC 2026 SATURDAY", "PITC 2026 SUNDAY"]),
    ("share_file3.xlsx", ["2026"]),
    ("share_file.xlsx", ["2026"]),
    ("share_file3.xlsx", ["2025"]),
    ("share_file.xlsx", ["2025"]),
    ("share_file3.xlsx", ["2024 150!!"]),
    ("share_file.xlsx", ["2024 MENGLEMBU"]),
    ("share_file3.xlsx", ["2023 POWER!", "PAST", "2022", "Sheet1", "online", "new online class", "RMCO"]),
]


def normalize_name(name):
    return re.sub(r"\s+", " ", str(name or "").strip().upper())


def compact_name(name):
    return re.sub(r"[^A-Z0-9]+", "", str(name or "").upper())


def parse_grade(value):
    if value is None or isinstance(value, (date, datetime, int, float)):
        return None
    raw = re.sub(r"\s+", " ", str(value).strip().upper())
    if not raw or raw in ("-", "N/A", "NONE", "GRADE"):
        return None
    # Standardize legacy spelling to GUP
    raw = re.sub(r"\bKUP\b", "GUP", raw)
    if raw in GRADE_TO_BELT_LEVEL:
        return GRADE_TO_BELT_LEVEL[raw]

    match = re.search(r"\b(\d+)\s*(?:ST|ND|RD|TH)?\s*(GUP|DAN)\b", raw)
    if match:
        num = int(match.group(1))
        kind = match.group(2)
        suffix = {1: "ST", 2: "ND", 3: "RD"}.get(num, "TH")
        key = f"{num}{suffix} {kind}"
        if key in GRADE_TO_BELT_LEVEL:
            return GRADE_TO_BELT_LEVEL[key]

    # Shorthand RMCO LVL codes like '1D', '2D', '1ST', '2ND', '3RD', '4TH'..'10TH'
    dan_short = re.fullmatch(r"(\d)D", raw)
    if dan_short:
        num = int(dan_short.group(1))
        suffix = {1: "ST", 2: "ND", 3: "RD"}.get(num, "TH")
        return GRADE_TO_BELT_LEVEL.get(f"{num}{suffix} DAN")

    gup_short = re.fullmatch(r"(\d{1,2})(?:ST|ND|RD|TH)", raw)
    if gup_short:
        num = int(gup_short.group(1))
        if 1 <= num <= 10:
            suffix = {1: "ST", 2: "ND", 3: "RD"}.get(num, "TH")
            return GRADE_TO_BELT_LEVEL.get(f"{num}{suffix} GUP")

    low = raw.lower()
    if "white" in low and "yellow" not in low:
        return "White Belt (10th Gup)"
    if "yellow tip" in low or "white yellow" in low:
        return "Yellow Tip (9th Gup)"
    if "yellow" in low and "green" not in low:
        return "Yellow Belt (8th Gup)"
    if "green tip" in low or "yellow green" in low:
        return "Green Tip (7th Gup)"
    if "green" in low and "blue" not in low:
        return "Green Belt (6th Gup)"
    if "blue tip" in low or "green blue" in low:
        return "Blue Tip (5th Gup)"
    if "blue" in low and "red" not in low:
        return "Blue Belt (4th Gup)"
    if "red tip" in low or "blue red" in low:
        return "Red Tip (3rd Gup)"
    if "red" in low and "black" not in low:
        return "Red Belt (2nd Gup)"
    if "black tip" in low or "red black" in low:
        return "Black Tip (1st Gup)"
    return None


def parse_phone(value):
    if value is None or isinstance(value, (date, datetime)):
        return None
    if isinstance(value, (int, float)):
        num = int(round(value))
        s = str(num)
        if s.startswith("1") and 8 <= len(s) <= 10:
            s = "0" + s
    else:
        s = re.sub(r"\s+", " ", str(value).strip())

    if not s or s.upper() in ("-", "N/A", "NONE", "CONTACT", "PHONE"):
        return None
    if "00:00:00" in s:
        return None
    # Exclude Malaysian IC numbers (e.g. 991020-08-5743)
    if re.fullmatch(r"\d{6}-\d{2}-\d{4}", s):
        return None

    # Handle cells containing two numbers or notes (take first valid phone)
    candidates = re.split(r"[/,;|\n]+", s)
    for part in candidates:
        cleaned = part.strip()
        # Strip non-phone labels like "(M)", "(F)", "(MOM)" and collapse double hyphens
        cleaned = re.sub(r"\([^)]*\)", "", cleaned).strip()
        cleaned = re.sub(r"^[A-Za-z:\s]+", "", cleaned).strip()
        cleaned = re.sub(r"-{2,}", "-", cleaned)
        digits = re.sub(r"\D", "", cleaned)
        if 8 <= len(digits) <= 13 and (
            digits.startswith("0")
            or digits.startswith("60")
            or digits.startswith("65")
            or digits.startswith("1")
        ):
            if digits.startswith("1") and len(digits) in (9, 10):
                cleaned = "0" + cleaned
            return cleaned[:40]
    return None


def local_db_settings():
    ini_path = Path(__file__).resolve().parent / "db.local.ini"
    if not ini_path.is_file():
        return {}
    settings = {}
    for line in ini_path.read_text(encoding="utf-8").splitlines():
        stripped = line.strip()
        if not stripped or stripped.startswith((";", "#")) or "=" not in stripped:
            continue
        key, value = stripped.split("=", 1)
        key = key.strip().lower()
        value = value.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in ('"', "'"):
            value = value[1:-1]
        settings[key] = value
    return settings


def connect_to_database():
    local = local_db_settings()
    return mysql.connector.connect(
        host=os.getenv("TAEKWONDO_DB_HOST") or local.get("host", "127.0.0.1"),
        port=int(os.getenv("TAEKWONDO_DB_PORT") or local.get("port", "3306")),
        database=os.getenv("TAEKWONDO_DB_NAME") or local.get("name", "taekwondo_management"),
        user=os.getenv("TAEKWONDO_DB_USER") or local.get("user", "root"),
        password=os.getenv("TAEKWONDO_DB_PASS") if "TAEKWONDO_DB_PASS" in os.environ else local.get("pass", ""),
        connection_timeout=10,
    )


def scan_sheet(ws, filename, sheet_name):
    """
    Yield (english_name, belt_level_or_none, phone_or_none) from a worksheet.
    Dynamically detects repeated header rows inside the same sheet.
    """
    name_col = None
    grade_col = None
    contact_col = None
    is_comp = "competirion" in filename.lower() or "competition" in filename.lower()

    for r in range(1, ws.max_row + 1):
        max_c = min(30, ws.max_column)
        row_vals = [ws.cell(r, c).value for c in range(1, max_c + 1)]
        if not any(v is not None and str(v).strip() for v in row_vals):
            continue

        if is_comp and any(v is not None and "coach" in str(v).lower() for v in row_vals[:4]):
            break

        upper_vals = [str(v or "").strip().upper() for v in row_vals]

        # Detect header row (can repeat multiple times in club rosters)
        if "NAME" in upper_vals and (
            "NO" in upper_vals
            or "GRADE" in upper_vals
            or "LVL" in upper_vals
            or "CONTACT" in upper_vals
        ):
            name_col = upper_vals.index("NAME") + 1
            if "GRADE" in upper_vals:
                grade_col = upper_vals.index("GRADE") + 1
            elif "LVL" in upper_vals:
                grade_col = upper_vals.index("LVL") + 1
            else:
                grade_col = None
            contact_col = upper_vals.index("CONTACT") + 1 if "CONTACT" in upper_vals else None
            if sheet_name.upper() == "PAST" and grade_col is None and contact_col is None:
                grade_col = name_col + 2
                contact_col = name_col + 3
            continue

        if name_col is None:
            continue

        c1 = ws.cell(r, name_col).value
        c2 = ws.cell(r, name_col + 1).value if name_col + 1 <= ws.max_column else None
        eng = str(c2).strip() if (c2 is not None and str(c2).strip()) else str(c1 or "").strip()
        if not eng or eng.upper() in ("NAME", "NO"):
            continue

        belt = None
        phone = None

        if grade_col and grade_col <= ws.max_column:
            raw_g = ws.cell(r, grade_col).value
            belt = parse_grade(raw_g)
            # In PAST sheet, some shifted rows store CONTACT directly in the grade column
            if belt is None and sheet_name.upper() == "PAST":
                maybe_phone = parse_phone(raw_g)
                if maybe_phone:
                    phone = maybe_phone

        if contact_col and contact_col <= ws.max_column:
            raw_p = ws.cell(r, contact_col).value
            parsed_p = parse_phone(raw_p)
            if parsed_p:
                phone = parsed_p

        if belt or phone:
            yield eng, belt, phone


def collect_dataset_profiles(dataset_dir, sources):
    """
    Scan workbooks in recency priority order.
    Returns dicts keyed by normalized name -> (value, source_label).
    """
    belt_by_name = {}
    phone_by_name = {}
    wb_cache = {}
    scanned_sheets = []

    try:
        for fname, sheet_list in sources:
            fpath = dataset_dir / fname
            if not fpath.is_file():
                continue
            if fname not in wb_cache:
                wb_cache[fname] = load_workbook(fpath, data_only=True)
            wb = wb_cache[fname]
            for sname in sheet_list:
                if sname not in wb.sheetnames:
                    continue
                scanned_sheets.append(f"{fname}:{sname}")
                for eng, belt, phone in scan_sheet(wb[sname], fname, sname):
                    nn = normalize_name(eng)
                    source_tag = f"{fname}:{sname}"
                    targets = [nn]
                    if nn in NAME_ALIASES:
                        targets.append(NAME_ALIASES[nn])
                    for target in targets:
                        if belt:
                            existing = belt_by_name.get(target)
                            if existing is None or BELT_RANK.get(belt, 0) > BELT_RANK.get(existing[0], 0):
                                belt_by_name[target] = (belt, source_tag)
                        if phone and target not in phone_by_name:
                            phone_by_name[target] = (phone, source_tag)
    finally:
        for wb in wb_cache.values():
            wb.close()

    return belt_by_name, phone_by_name, scanned_sheets


def sync_students_to_mysql(belt_by_name, phone_by_name, overwrite=False, apply=False):
    conn = connect_to_database()
    try:
        cur = conn.cursor(dictionary=True)
        cur.execute("SELECT id, student_code, full_name, belt_level, phone FROM students ORDER BY id")
        db_students = cur.fetchall()

        # Build compact lookup as secondary fallback (handles spacing/apostrophe differences only)
        belt_by_compact = {}
        for k, v in belt_by_name.items():
            ck = compact_name(k)
            if ck and ck not in belt_by_compact:
                belt_by_compact[ck] = v
        phone_by_compact = {}
        for k, v in phone_by_name.items():
            ck = compact_name(k)
            if ck and ck not in phone_by_compact:
                phone_by_compact[ck] = v

        planned_updates = []
        belt_updates = 0
        phone_updates = 0
        already_up_to_date = 0
        kept_higher_belt = 0

        for stu in db_students:
            nn = normalize_name(stu["full_name"])
            ck = compact_name(stu["full_name"])

            ds_belt_info = belt_by_name.get(nn) or belt_by_compact.get(ck)
            ds_phone_info = phone_by_name.get(nn) or phone_by_compact.get(ck)

            cur_belt = (stu.get("belt_level") or "").strip()
            cur_phone = (stu.get("phone") or "").strip()

            new_belt = None
            new_phone = None

            if ds_belt_info:
                ds_belt, _src = ds_belt_info
                if not cur_belt:
                    new_belt = ds_belt
                elif overwrite and cur_belt != ds_belt:
                    new_belt = ds_belt
                elif cur_belt != ds_belt:
                    # Only auto-upgrade if dataset rank is strictly higher than DB rank
                    if BELT_RANK.get(ds_belt, 0) > BELT_RANK.get(cur_belt, 0):
                        new_belt = ds_belt
                    else:
                        kept_higher_belt += 1

            if ds_phone_info:
                ds_phone, _src = ds_phone_info
                if not cur_phone:
                    new_phone = ds_phone
                elif overwrite and cur_phone != ds_phone:
                    new_phone = ds_phone

            if new_belt or new_phone:
                if new_belt:
                    belt_updates += 1
                if new_phone:
                    phone_updates += 1
                planned_updates.append(
                    {
                        "id": int(stu["id"]),
                        "student_code": stu["student_code"],
                        "full_name": stu["full_name"],
                        "old_belt": cur_belt or None,
                        "new_belt": new_belt,
                        "belt_source": ds_belt_info[1] if ds_belt_info else None,
                        "old_phone": cur_phone or None,
                        "new_phone": new_phone,
                        "phone_source": ds_phone_info[1] if ds_phone_info else None,
                    }
                )
            elif ds_belt_info or ds_phone_info:
                already_up_to_date += 1

        if apply and planned_updates:
            if not conn.in_transaction:
                conn.start_transaction()
            write_cur = conn.cursor()
            for item in planned_updates:
                sets = []
                params = []
                if item["new_belt"] is not None:
                    sets.append("belt_level = %s")
                    params.append(item["new_belt"])
                if item["new_phone"] is not None:
                    sets.append("phone = %s")
                    params.append(item["new_phone"])
                params.append(item["id"])
                write_cur.execute(
                    f"UPDATE students SET {', '.join(sets)} WHERE id = %s",
                    params,
                )
            conn.commit()
            write_cur.close()

        cur.execute(
            "SELECT COUNT(*) AS total, "
            "SUM(belt_level IS NOT NULL AND belt_level <> '') AS with_belt, "
            "SUM(phone IS NOT NULL AND phone <> '') AS with_phone "
            "FROM students"
        )
        post_stats = cur.fetchone()
        cur.close()

        return {
            "total_students": len(db_students),
            "planned_rows": len(planned_updates),
            "belt_updates": belt_updates,
            "phone_updates": phone_updates,
            "already_up_to_date": already_up_to_date,
            "kept_higher_belt": kept_higher_belt,
            "sample_updates": planned_updates[:15],
            "post_stats": post_stats,
        }
    except Exception:
        conn.rollback()
        raise
    finally:
        conn.close()


MALAYSIA_MOBILE_PREFIXES = [
    ("010", 7),
    ("011", 8),
    ("012", 7),
    ("013", 7),
    ("014", 7),
    ("016", 7),
    ("017", 7),
    ("018", 7),
    ("019", 7),
]


def generate_random_phone(rng, used_phones):
    while True:
        prefix, digit_len = rng.choice(MALAYSIA_MOBILE_PREFIXES)
        low = 10 ** (digit_len - 1)
        high = (10 ** digit_len) - 1
        candidate = f"{prefix}-{rng.randint(low, high)}"
        if candidate not in used_phones:
            used_phones.add(candidate)
            return candidate


def generate_random_belt(rng, training_duration_months):
    if training_duration_months is None:
        choices = [
            ("White Belt (10th Gup)", 35),
            ("Yellow Tip (9th Gup)", 30),
            ("Yellow Belt (8th Gup)", 20),
            ("Green Tip (7th Gup)", 15),
        ]
    else:
        months = float(training_duration_months)
        if months <= 3.0:
            choices = [
                ("White Belt (10th Gup)", 65),
                ("Yellow Tip (9th Gup)", 30),
                ("Yellow Belt (8th Gup)", 5),
            ]
        elif months <= 6.0:
            choices = [
                ("White Belt (10th Gup)", 15),
                ("Yellow Tip (9th Gup)", 45),
                ("Yellow Belt (8th Gup)", 30),
                ("Green Tip (7th Gup)", 10),
            ]
        elif months <= 10.0:
            choices = [
                ("Yellow Belt (8th Gup)", 20),
                ("Green Tip (7th Gup)", 35),
                ("Green Belt (6th Gup)", 30),
                ("Blue Tip (5th Gup)", 15),
            ]
        elif months <= 14.0:
            choices = [
                ("Green Belt (6th Gup)", 15),
                ("Blue Tip (5th Gup)", 30),
                ("Blue Belt (4th Gup)", 35),
                ("Red Tip (3rd Gup)", 20),
            ]
        else:
            choices = [
                ("Blue Belt (4th Gup)", 15),
                ("Red Tip (3rd Gup)", 30),
                ("Red Belt (2nd Gup)", 30),
                ("Black Tip (1st Gup)", 20),
                ("Black Belt (1st Dan)", 5),
            ]
    labels, weights = zip(*choices)
    return rng.choices(labels, weights=weights, k=1)[0]


def fill_missing_random_profiles(seed=2026, apply=False):
    rng = random.Random(seed)
    conn = connect_to_database()
    try:
        cur = conn.cursor(dictionary=True)
        cur.execute(
            """
            SELECT s.id, s.student_code, s.full_name, s.belt_level, s.phone,
                   sdf.training_duration_months
            FROM students s
            LEFT JOIN student_dataset_features sdf ON sdf.student_id = s.id
            ORDER BY s.id
            """
        )
        rows = cur.fetchall()
        used_phones = {
            (r.get("phone") or "").strip()
            for r in rows
            if (r.get("phone") or "").strip()
        }

        planned = []
        belt_filled = 0
        phone_filled = 0
        for row in rows:
            cur_belt = (row.get("belt_level") or "").strip()
            cur_phone = (row.get("phone") or "").strip()
            new_belt = None
            new_phone = None
            if not cur_belt:
                new_belt = generate_random_belt(rng, row.get("training_duration_months"))
                belt_filled += 1
            if not cur_phone:
                new_phone = generate_random_phone(rng, used_phones)
                phone_filled += 1
            if new_belt or new_phone:
                planned.append(
                    {
                        "id": int(row["id"]),
                        "student_code": row["student_code"],
                        "full_name": row["full_name"],
                        "new_belt": new_belt,
                        "new_phone": new_phone,
                    }
                )

        if apply and planned:
            if not conn.in_transaction:
                conn.start_transaction()
            write_cur = conn.cursor()
            for item in planned:
                sets = []
                params = []
                if item["new_belt"] is not None:
                    sets.append("belt_level = %s")
                    params.append(item["new_belt"])
                if item["new_phone"] is not None:
                    sets.append("phone = %s")
                    params.append(item["new_phone"])
                params.append(item["id"])
                write_cur.execute(
                    f"UPDATE students SET {', '.join(sets)} WHERE id = %s",
                    params,
                )
            conn.commit()
            write_cur.close()

        cur.execute(
            "SELECT COUNT(*) AS total, "
            "SUM(belt_level IS NOT NULL AND belt_level <> '') AS with_belt, "
            "SUM(phone IS NOT NULL AND phone <> '') AS with_phone "
            "FROM students"
        )
        post_stats = cur.fetchone()
        cur.close()

        return {
            "total_students": len(rows),
            "planned_rows": len(planned),
            "belt_filled": belt_filled,
            "phone_filled": phone_filled,
            "sample": planned[:10],
            "post_stats": post_stats,
        }
    except Exception:
        conn.rollback()
        raise
    finally:
        conn.close()


def main():
    parser = argparse.ArgumentParser(
        description="Sync student belt grades and phone numbers from dataset Excel workbooks into MySQL."
    )
    parser.add_argument(
        "--dataset-dir",
        type=Path,
        default=DEFAULT_DATASET_DIR,
        help="Folder containing competirion record.xlsx, share_file3.xlsx, and share_file.xlsx.",
    )
    parser.add_argument(
        "--competition-only",
        action="store_true",
        help="Only read belt grades and phone numbers from competirion record.xlsx.",
    )
    parser.add_argument(
        "--overwrite",
        action="store_true",
        help="Overwrite existing non-empty belt_level and phone values in MySQL.",
    )
    parser.add_argument(
        "--fill-missing-random",
        action="store_true",
        help="Randomly generate realistic Malaysian phone numbers and ITF Gup/Dan belt levels for remaining NULL rows.",
    )
    parser.add_argument(
        "--seed",
        type=int,
        default=2026,
        help="Random seed used with --fill-missing-random (default: 2026).",
    )
    parser.add_argument(
        "--apply",
        action="store_true",
        help="Commit the updates to MySQL. Without this flag, runs a dry run.",
    )
    args = parser.parse_args()

    if args.fill_missing_random:
        result = fill_missing_random_profiles(seed=args.seed, apply=args.apply)
        mode = "APPLIED" if args.apply else "DRY RUN"
        print(f"[{mode}] Random fill for remaining NULL profiles (seed={args.seed}):")
        print(
            f"  Students updated : {result['planned_rows']} "
            f"(belt_level={result['belt_filled']}, phone={result['phone_filled']})"
        )
        if result["sample"]:
            print("\nSample generated values:")
            for item in result["sample"]:
                print(
                    f"  - {item['student_code']} {item['full_name']}: "
                    f"belt={item['new_belt'] or '(existing)'} | "
                    f"phone={item['new_phone'] or '(existing)'}"
                )
        if args.apply:
            st = result["post_stats"]
            print(
                f"\nPost-update DB totals: {st['total']} students | "
                f"{int(st['with_belt'])} with belt_level | {int(st['with_phone'])} with phone."
            )
        else:
            print("\nDry run only. Re-run with --apply to write generated values into MySQL.")
        return 0

    sources = [DEFAULT_SOURCES[0]] if args.competition_only else DEFAULT_SOURCES
    belt_by_name, phone_by_name, scanned_sheets = collect_dataset_profiles(
        args.dataset_dir, sources
    )

    print(f"Scanned {len(scanned_sheets)} sheet(s) across dataset folder: {args.dataset_dir}")
    print(
        f"Extracted unique profiles: {len(belt_by_name)} with belt grades, "
        f"{len(phone_by_name)} with phone numbers."
    )

    summary = sync_students_to_mysql(
        belt_by_name, phone_by_name, overwrite=args.overwrite, apply=args.apply
    )

    mode = "APPLIED" if args.apply else "DRY RUN"
    print(f"\n[{mode}] Students in DB: {summary['total_students']}")
    print(
        f"  Students to update : {summary['planned_rows']} "
        f"(belt_level={summary['belt_updates']}, phone={summary['phone_updates']})"
    )
    print(
        f"  Already up-to-date : {summary['already_up_to_date']} "
        f"(preserved higher existing belt={summary['kept_higher_belt']})"
    )
    if summary["sample_updates"]:
        print("\nSample updates:")
        for u in summary["sample_updates"][:10]:
            print(
                f"  - {u['student_code']} {u['full_name']}: "
                f"belt={u['old_belt']} -> {u['new_belt'] or '(unchanged)'} | "
                f"phone={u['old_phone']} -> {u['new_phone'] or '(unchanged)'}"
            )
    if args.apply:
        st = summary["post_stats"]
        print(
            f"\nPost-update DB totals: {st['total']} students | "
            f"{int(st['with_belt'])} with belt_level | {int(st['with_phone'])} with phone."
        )
    else:
        print("\nDry run only. Re-run with --apply to write updates into MySQL.")
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (mysql.connector.Error, OSError, ValueError) as error:
        print(f"Sync failed: {error}", file=sys.stderr)
        sys.exit(1)
