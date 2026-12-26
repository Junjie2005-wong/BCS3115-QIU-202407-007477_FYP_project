#!/usr/bin/env python3
"""
Validate and import the Perak Tourism International Invitation Taekwon-Do
Championship 2026 (PTIITC 2026) competition workbook into MySQL.

Domain rules implemented:
  - Null / blank METAL cell means the competitor lost (outcome='Lose',
    achievement_type='Competition Participant (No Medal)', result_score=0).
  - Gift/trophy emoji (e.g. '🎁(sparring)') is recorded as Champion (Gold).
  - Friday sheet covers age group '13-17'; Saturday covers '12 and below';
    Sunday derives age group from each category description.
  - Special category codes such as 'BC30??-' are stripped/ignored; only
    IND (Individual) vs Team and discipline (Pattern / Sparring) are kept.
  - Only Sunday includes Team events; Friday and Saturday are strictly
    Individual (IND) Pattern and Sparring.
  - Coach lists at the bottom of each sheet are automatically excluded.

Idempotency:
  - Re-running with --apply updates competition_records by source_key,
    reuses existing competitions rows and attendance rows, and replaces
    only the previously imported PTIITC 2026 achievements for those event dates.
"""

import argparse
import csv
import os
import re
import secrets
import sys
from collections import Counter
from datetime import date, timedelta
from pathlib import Path

import mysql.connector
from openpyxl import load_workbook


DEFAULT_WORKBOOK = (
    Path(__file__).resolve().parent.parent
    / "dataset"
    / "competirion record.xlsx"
)
DEFAULT_FRIDAY_DATE = "2026-07-24"
COMPETITION_TITLE = "Perak International Taekwon-Do Championship 2026"
COMPETITION_SHORT = "PITC 2026"
DEFAULT_LOCATION = "ILKKM Sultan Azlan Shah, Tanjung Rambutan, Perak"

# Verified spelling variants between PTIITC 2026 workbook and 500_student_dataset.xlsx
NAME_ALIASES = {
    "H'NG CHENG FU": "HENG CHENG FU",
    "LOH MEI QI": "LUO MEI QI",
}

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

MEDAL_META = {
    "Gold": {
        "achievement_type": "Champion (Gold)",
        "outcome": "Win",
        "result_score": 3,
    },
    "Silver": {
        "achievement_type": "First Runner-up (Silver)",
        "outcome": "Win",
        "result_score": 2,
    },
    "Bronze": {
        "achievement_type": "Second Runner-up (Bronze)",
        "outcome": "Win",
        "result_score": 1,
    },
    "None": {
        "achievement_type": "Competition Participant (No Medal)",
        "outcome": "Lose",
        "result_score": 0,
    },
}

COMPETITION_RECORDS_DDL = """
CREATE TABLE IF NOT EXISTS competition_records (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id INT UNSIGNED NOT NULL,
  competition_id INT UNSIGNED NULL,
  source_key VARCHAR(120) NOT NULL UNIQUE,
  competition_name VARCHAR(150) NOT NULL,
  competition_day ENUM('Friday', 'Saturday', 'Sunday') NOT NULL,
  event_date DATE NOT NULL,
  age_group VARCHAR(40) NOT NULL,
  belt_grade VARCHAR(50) NOT NULL,
  event_format ENUM('IND', 'Team') NOT NULL,
  discipline VARCHAR(40) NOT NULL,
  medal ENUM('Gold', 'Silver', 'Bronze', 'None') NOT NULL DEFAULT 'None',
  outcome ENUM('Win', 'Lose') NOT NULL DEFAULT 'Lose',
  result_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_competition_records_student_date (student_id, event_date),
  KEY idx_competition_records_format_outcome (event_format, outcome),
  CONSTRAINT fk_competition_records_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
  CONSTRAINT fk_competition_records_competition FOREIGN KEY (competition_id) REFERENCES competitions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
"""


class DatasetError(ValueError):
    pass


def normalize_name(name):
    return re.sub(r"\s+", " ", str(name or "").strip().upper())


def clean_phone(value):
    text = str(value or "").strip()
    if not text:
        return None
    return text[:40]


def normalize_grade(value, sheet_name, row_number):
    raw = re.sub(r"\s+", " ", str(value or "").strip().upper())
    if not raw:
        raise DatasetError(f"{sheet_name} row {row_number}: GRADE is missing.")
    # Standardize legacy spelling to GUP
    raw = re.sub(r"\bKUP\b", "GUP", raw)
    if raw in GRADE_TO_BELT_LEVEL:
        return GRADE_TO_BELT_LEVEL[raw]
    match = re.search(r"(\d+)\s*(?:ST|ND|RD|TH)?\s*(GUP|DAN)", raw)
    if match:
        num = int(match.group(1))
        kind = match.group(2)
        suffix = {1: "ST", 2: "ND", 3: "RD"}.get(num, "TH")
        key = f"{num}{suffix} {kind}"
        if key in GRADE_TO_BELT_LEVEL:
            return GRADE_TO_BELT_LEVEL[key]
    raise DatasetError(f"{sheet_name} row {row_number}: unsupported GRADE {value!r}.")


def symbol_to_medal(symbol):
    token = str(symbol or "").strip()
    if token in ("1", "1.0", "\U0001f381", "\U0001f3c6"):
        return "Gold"
    if token in ("2", "2.0"):
        return "Silver"
    if token in ("3", "3.0"):
        return "Bronze"
    if token == "":
        return "None"
    return None


def parse_fri_sat_medals(raw_medal, sheet_name, row_number):
    """
    Parse Friday / Saturday METAL cells.
    Per domain rules:
      - Friday and Saturday ONLY have Individual (IND) Pattern and Sparring.
      - Null/blank cell means the student lost (None / Lose).
      - Gift emoji (🎁) means Champion (Gold).
    """
    text = str(raw_medal or "").strip()
    if not text:
        return [("IND", "Pattern / Sparring", "None")]

    matches = re.findall(r"([123\U0001f381\U0001f3c6])\s*[\(\uff08]\s*([^\)\uff09]+?)\s*[\)\uff09]", text)
    if not matches:
        medal = symbol_to_medal(text)
        if medal is None:
            raise DatasetError(
                f"{sheet_name} row {row_number}: could not parse METAL value {raw_medal!r}."
            )
        return [("IND", "Pattern / Sparring", medal)]

    parsed = []
    for sym, label in matches:
        medal = symbol_to_medal(sym)
        if medal is None:
            raise DatasetError(
                f"{sheet_name} row {row_number}: unsupported medal symbol {sym!r}."
            )
        low = label.strip().lower()
        if "pattern" in low:
            discipline = "Pattern"
        elif "sparring" in low:
            # Friday/Saturday strictly IND Pattern & Sparring (no Team on Fri/Sat)
            discipline = "Sparring"
        else:
            discipline = label.strip().title()
        parsed.append(("IND", discipline, medal))
    return parsed


def parse_sunday_category(raw_category, row_number):
    """
    Parse Sunday CATEGORY cell while ignoring special BC30?? codes.
    Returns (event_format, discipline, age_group).
    """
    text = str(raw_category or "").strip()
    if not text:
        raise DatasetError(f"PITC 2026 SUNDAY row {row_number}: CATEGORY is missing.")

    # Ignore special code prefix like BC3038-, BC3020B-, BC3012A-, BC3063-
    stripped = re.sub(r"^\s*BC\d+[A-Z]?\s*-\s*", "", text, flags=re.IGNORECASE).strip()
    upper = stripped.upper()

    if re.search(r"\bTEAM\b", upper):
        event_format = "Team"
    elif re.search(r"\bIND\.?\b", upper) or "INDIVIDUAL" in upper:
        event_format = "IND"
    else:
        raise DatasetError(
            f"PITC 2026 SUNDAY row {row_number}: could not detect IND or Team in {raw_category!r}."
        )

    if "SPARRING" in upper:
        discipline = "Sparring"
    elif "PATTERN" in upper:
        discipline = "Pattern"
    else:
        discipline = "General"

    age_range = re.search(r"\b(\d{1,2})\s*-\s*(\d{1,2})\s*YEARS?\b", upper)
    age_above = re.search(r"\b(\d{1,2})\s*YEARS?\s+AND\s+ABOVE\b", upper)
    age_single = re.search(r"\b(\d{1,2})\s*YEARS?\b", upper)
    if age_range:
        age_group = f"{age_range.group(1)}-{age_range.group(2)}"
    elif age_above:
        age_group = f"{age_above.group(1)}+"
    elif age_single:
        age_group = f"{age_single.group(1)}"
    else:
        age_group = "Black Belt"

    return event_format, discipline, age_group


def is_coaches_marker(row_values):
    for val in row_values[:4]:
        if val is not None and "coach" in str(val).lower():
            return True
    return False


def find_header_row(ws, sheet_name):
    for r in range(1, min(10, ws.max_row + 1)):
        vals = [str(ws.cell(r, c).value or "").strip().upper() for c in range(1, ws.max_column + 1)]
        if "NO" in vals and "NAME" in vals and "GRADE" in vals:
            header_map = {}
            for idx, v in enumerate(vals, start=1):
                if v and v not in header_map:
                    header_map[v] = idx
            return r, header_map
    raise DatasetError(f"Sheet {sheet_name!r} does not contain expected NO / NAME / GRADE headers.")


def extract_competitor_name(ws, row_number, name_col):
    primary = str(ws.cell(row_number, name_col).value or "").strip()
    secondary = str(ws.cell(row_number, name_col + 1).value or "").strip()
    if secondary:
        return secondary, primary or None
    return primary, None


def parse_fri_sat_sheet(ws, sheet_name, day_name, age_group, event_date):
    header_row, hmap = find_header_row(ws, sheet_name)
    no_col = hmap["NO"]
    name_col = hmap["NAME"]
    grade_col = hmap["GRADE"]
    contact_col = hmap.get("CONTACT")
    medal_col = hmap.get("METAL") or hmap.get("MEDAL")
    if not medal_col:
        raise DatasetError(f"Sheet {sheet_name!r} is missing the METAL/MEDAL column.")

    comp_name = f"{COMPETITION_TITLE} ({COMPETITION_SHORT})"
    records = []
    competitors = []

    for r in range(header_row + 1, ws.max_row + 1):
        row_vals = [ws.cell(r, c).value for c in range(1, ws.max_column + 1)]
        if not any(v is not None and str(v).strip() for v in row_vals):
            continue
        if is_coaches_marker(row_vals):
            break

        no_val = ws.cell(r, no_col).value
        if no_val is None or not str(no_val).strip().isdigit():
            continue

        eng_name, cn_name = extract_competitor_name(ws, r, name_col)
        if not eng_name:
            raise DatasetError(f"{sheet_name} row {r}: competitor name is missing.")

        belt_grade = normalize_grade(ws.cell(r, grade_col).value, sheet_name, r)
        phone = clean_phone(ws.cell(r, contact_col).value) if contact_col else None
        raw_medal = ws.cell(r, medal_col).value
        entries = parse_fri_sat_medals(raw_medal, sheet_name, r)

        competitors.append(
            {
                "sheet": sheet_name,
                "day": day_name,
                "no": int(str(no_val).strip()),
                "english_name": eng_name,
                "chinese_name": cn_name,
                "belt_grade": belt_grade,
                "phone": phone,
                "age_group": age_group,
                "event_date": event_date,
            }
        )

        for idx, (event_format, discipline, medal) in enumerate(entries, start=1):
            meta = MEDAL_META[medal]
            source_key = f"PITC2026:{day_name.upper()}:NO{int(str(no_val).strip())}:E{idx}"
            if medal == "None":
                ach_title = f"{COMPETITION_TITLE} ({COMPETITION_SHORT}) - {day_name} Individual Pattern/Sparring (Age {age_group})"
            else:
                ach_title = f"{COMPETITION_TITLE} ({COMPETITION_SHORT}) - {day_name} Individual {discipline} (Age {age_group})"

            records.append(
                {
                    "source_key": source_key,
                    "competition_name": comp_name,
                    "competition_day": day_name,
                    "event_date": event_date,
                    "english_name": eng_name,
                    "chinese_name": cn_name,
                    "phone": phone,
                    "age_group": age_group,
                    "belt_grade": belt_grade,
                    "event_format": event_format,
                    "discipline": discipline,
                    "medal": medal,
                    "outcome": meta["outcome"],
                    "result_score": meta["result_score"],
                    "achievement_type": meta["achievement_type"],
                    "achievement_title": ach_title[:150],
                }
            )

    return competitors, records


def parse_sunday_sheet(ws, sheet_name, event_date):
    header_row, hmap = find_header_row(ws, sheet_name)
    no_col = hmap["NO"]
    name_col = hmap["NAME"]
    grade_col = hmap["GRADE"]
    contact_col = hmap.get("CONTACT")
    category_col = hmap.get("CATEGORY")
    medal_col = hmap.get("METAL") or hmap.get("MEDAL")
    if not category_col or not medal_col:
        raise DatasetError(f"Sheet {sheet_name!r} is missing CATEGORY or METAL/MEDAL column.")

    comp_name = f"{COMPETITION_TITLE} ({COMPETITION_SHORT})"
    records = []
    competitors = []
    current = None
    event_seq = 0

    for r in range(header_row + 1, ws.max_row + 1):
        row_vals = [ws.cell(r, c).value for c in range(1, ws.max_column + 1)]
        if not any(v is not None and str(v).strip() for v in row_vals):
            continue
        if is_coaches_marker(row_vals):
            break

        no_val = ws.cell(r, no_col).value
        if no_val is not None and str(no_val).strip().isdigit():
            eng_name, cn_name = extract_competitor_name(ws, r, name_col)
            if not eng_name:
                raise DatasetError(f"{sheet_name} row {r}: competitor name is missing.")
            belt_grade = normalize_grade(ws.cell(r, grade_col).value, sheet_name, r)
            phone = clean_phone(ws.cell(r, contact_col).value) if contact_col else None
            current = {
                "sheet": sheet_name,
                "day": "Sunday",
                "no": int(str(no_val).strip()),
                "english_name": eng_name,
                "chinese_name": cn_name,
                "belt_grade": belt_grade,
                "phone": phone,
                "event_date": event_date,
            }
            competitors.append(current)
            event_seq = 0

        cat_val = ws.cell(r, category_col).value
        if cat_val is None or not str(cat_val).strip():
            continue
        if current is None:
            raise DatasetError(f"{sheet_name} row {r}: category row appeared before any competitor.")

        event_seq += 1
        event_format, discipline, age_group = parse_sunday_category(cat_val, r)
        raw_medal = ws.cell(r, medal_col).value
        medal = symbol_to_medal(raw_medal)
        if medal is None:
            raise DatasetError(
                f"{sheet_name} row {r}: unsupported Sunday METAL value {raw_medal!r}."
            )
        meta = MEDAL_META[medal]
        fmt_label = "Individual" if event_format == "IND" else "Team"
        ach_title = f"{COMPETITION_TITLE} ({COMPETITION_SHORT}) - Sunday {fmt_label} {discipline} (Age {age_group})"
        source_key = f"PITC2026:SUNDAY:NO{current['no']}:E{event_seq}"

        records.append(
            {
                "source_key": source_key,
                "competition_name": comp_name,
                "competition_day": "Sunday",
                "event_date": event_date,
                "english_name": current["english_name"],
                "chinese_name": current["chinese_name"],
                "phone": current["phone"],
                "age_group": age_group,
                "belt_grade": current["belt_grade"],
                "event_format": event_format,
                "discipline": discipline,
                "medal": medal,
                "outcome": meta["outcome"],
                "result_score": meta["result_score"],
                "achievement_type": meta["achievement_type"],
                "achievement_title": ach_title[:150],
            }
        )

    return competitors, records


def read_competition_workbook(workbook_path, friday_date):
    saturday_date = friday_date + timedelta(days=1)
    sunday_date = friday_date + timedelta(days=2)

    wb = load_workbook(workbook_path, data_only=True)
    try:
        sheet_by_day = {}
        for name in wb.sheetnames:
            upper = name.upper()
            if "FRIDAY" in upper:
                sheet_by_day["Friday"] = name
            elif "SATURDAY" in upper:
                sheet_by_day["Saturday"] = name
            elif "SUNDAY" in upper:
                sheet_by_day["Sunday"] = name

        missing = [d for d in ("Friday", "Saturday", "Sunday") if d not in sheet_by_day]
        if missing:
            raise DatasetError(
                f"Workbook is missing expected day sheet(s): {', '.join(missing)}. "
                f"Found sheets: {wb.sheetnames}"
            )

        all_competitors = []
        all_records = []

        c_fri, r_fri = parse_fri_sat_sheet(
            wb[sheet_by_day["Friday"]], sheet_by_day["Friday"], "Friday", "13-17", friday_date
        )
        all_competitors.extend(c_fri)
        all_records.extend(r_fri)

        c_sat, r_sat = parse_fri_sat_sheet(
            wb[sheet_by_day["Saturday"]], sheet_by_day["Saturday"], "Saturday", "12 and below", saturday_date
        )
        all_competitors.extend(c_sat)
        all_records.extend(r_sat)

        c_sun, r_sun = parse_sunday_sheet(
            wb[sheet_by_day["Sunday"]], sheet_by_day["Sunday"], sunday_date
        )
        all_competitors.extend(c_sun)
        all_records.extend(r_sun)

        if not all_records:
            raise DatasetError("No competition records were parsed from the workbook.")

        return all_competitors, all_records
    finally:
        wb.close()


def export_clean_csv(records, csv_path):
    fieldnames = [
        "source_key",
        "competition_day",
        "event_date",
        "english_name",
        "chinese_name",
        "age_group",
        "belt_grade",
        "event_format",
        "discipline",
        "medal",
        "outcome",
        "result_score",
        "achievement_type",
        "achievement_title",
        "phone",
    ]
    csv_path.parent.mkdir(parents=True, exist_ok=True)
    with csv_path.open("w", newline="", encoding="utf-8-sig") as f:
        writer = csv.DictWriter(f, fieldnames=fieldnames)
        writer.writeheader()
        for rec in records:
            row = {k: rec.get(k, "") for k in fieldnames}
            row["event_date"] = rec["event_date"].isoformat()
            writer.writerow(row)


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


def next_student_code(existing_codes):
    max_num = 0
    for code in existing_codes:
        m = re.fullmatch(r"TKD(\d+)", str(code or "").strip().upper())
        if m:
            max_num = max(max_num, int(m.group(1)))
    while True:
        max_num += 1
        candidate = f"TKD{max_num:04d}"
        if candidate not in existing_codes:
            existing_codes.add(candidate)
            return candidate


def import_to_mysql(records, location):
    conn = connect_to_database()
    try:
        ddl_cur = conn.cursor()
        ddl_cur.execute(COMPETITION_RECORDS_DDL)
        ddl_cur.close()

        if not conn.in_transaction:
            conn.start_transaction()
        cur = conn.cursor(dictionary=True)

        # 1. Load existing students for name matching
        cur.execute("SELECT id, student_code, full_name, belt_level, phone FROM students FOR UPDATE")
        db_students = cur.fetchall()
        by_norm_name = {}
        existing_codes = set()
        for row in db_students:
            existing_codes.add(str(row["student_code"]).strip().upper())
            norm = normalize_name(row["full_name"])
            if norm not in by_norm_name:
                by_norm_name[norm] = row

        # 2. Match or create student profiles & fill missing belt_level / phone
        write_cur = conn.cursor()
        matched_exact = 0
        matched_alias = 0
        created_students = []
        updated_belts = 0
        student_id_by_name = {}

        unique_competitors = {}
        for rec in records:
            norm = normalize_name(rec["english_name"])
            if norm not in unique_competitors:
                unique_competitors[norm] = rec

        for norm, rec in unique_competitors.items():
            student = by_norm_name.get(norm)
            if student is not None:
                matched_exact += 1
            elif norm in NAME_ALIASES and NAME_ALIASES[norm] in by_norm_name:
                student = by_norm_name[NAME_ALIASES[norm]]
                matched_alias += 1
            else:
                code = next_student_code(existing_codes)
                write_cur.execute(
                    """
                    INSERT INTO students (full_name, student_code, phone, belt_level, qr_token, account_status)
                    VALUES (%s, %s, %s, %s, %s, 'active')
                    """,
                    (
                        rec["english_name"],
                        code,
                        rec["phone"],
                        rec["belt_grade"],
                        secrets.token_hex(32),
                    ),
                )
                student = {
                    "id": write_cur.lastrowid,
                    "student_code": code,
                    "full_name": rec["english_name"],
                    "belt_level": rec["belt_grade"],
                    "phone": rec["phone"],
                }
                by_norm_name[norm] = student
                created_students.append((code, rec["english_name"], rec["belt_grade"]))

            student_id_by_name[norm] = int(student["id"])

            # Fill missing belt_level or phone on existing student profiles
            updates = []
            params = []
            if not (student.get("belt_level") or "").strip():
                updates.append("belt_level = %s")
                params.append(rec["belt_grade"])
                updated_belts += 1
            if not (student.get("phone") or "").strip() and rec.get("phone"):
                updates.append("phone = %s")
                params.append(rec["phone"])
            if updates:
                params.append(int(student["id"]))
                write_cur.execute(
                    f"UPDATE students SET {', '.join(updates)} WHERE id = %s",
                    params,
                )

        # 3. Reuse existing multi-day competition event in `competitions` (or create one if absent)
        cur.execute("SHOW COLUMNS FROM competitions LIKE 'end_date'")
        has_end_date = cur.fetchone() is not None
        if not has_end_date:
            write_cur.execute("ALTER TABLE competitions ADD COLUMN end_date DATE NULL AFTER event_date")

        event_dates = sorted({rec["event_date"] for rec in records})
        min_date = event_dates[0]
        max_date = event_dates[-1]

        cur.execute(
            """
            SELECT id, event_date, end_date, location
            FROM competitions
            WHERE LOWER(name) = LOWER(%s)
               OR LOWER(name) LIKE '%perak international taekwon-do championship 2026%'
               OR LOWER(name) LIKE '%ptiitc 2026%'
               OR LOWER(name) LIKE '%pitc 2026%'
            ORDER BY id ASC
            LIMIT 1
            """,
            (COMPETITION_TITLE,),
        )
        existing_comp = cur.fetchone()
        if existing_comp:
            main_comp_id = int(existing_comp["id"])
            existing_start = existing_comp["event_date"] or min_date
            existing_end = existing_comp["end_date"] or max_date
            final_start = min(existing_start, min_date)
            final_end = max(existing_end, max_date)
            final_loc = (existing_comp.get("location") or "").strip() or location
            write_cur.execute(
                "UPDATE competitions SET event_date = %s, end_date = %s, location = %s WHERE id = %s",
                (final_start, final_end, final_loc, main_comp_id),
            )
        else:
            write_cur.execute(
                "INSERT INTO competitions (name, event_date, end_date, location) VALUES (%s, %s, %s, %s)",
                (COMPETITION_TITLE, min_date, max_date, location),
            )
            main_comp_id = int(write_cur.lastrowid)

        competition_id_by_day = {
            "Friday": main_comp_id,
            "Saturday": main_comp_id,
            "Sunday": main_comp_id,
        }

        # 4. Idempotently replace previously imported PITC/PTIITC 2026 achievements & records for this competition
        placeholders = ", ".join(["%s"] * len(event_dates))
        write_cur.execute(
            f"""
            DELETE FROM achievements
            WHERE (title LIKE 'PITC 2026 (%'
                   OR title LIKE 'PTIITC 2026%'
                   OR title LIKE 'Perak International Taekwon-Do Championship 2026%'
                   OR title LIKE 'Perak Tourism International Invitation Taekwon-Do Championship 2026%')
              AND achieved_on IN ({placeholders})
            """,
            event_dates,
        )
        write_cur.execute(
            "DELETE FROM competition_records WHERE competition_id = %s OR source_key LIKE 'PTIITC2026:%' OR source_key LIKE 'PITC2026:%'",
            (main_comp_id,),
        )

        # 5. Upsert competition_records, competition attendance, and achievements
        att_seen = set()
        for rec in records:
            sid = student_id_by_name[normalize_name(rec["english_name"])]
            comp_id = competition_id_by_day[rec["competition_day"]]

            write_cur.execute(
                """
                INSERT INTO competition_records (
                    student_id, competition_id, source_key, competition_name,
                    competition_day, event_date, age_group, belt_grade,
                    event_format, discipline, medal, outcome, result_score
                ) VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
                ON DUPLICATE KEY UPDATE
                    student_id = VALUES(student_id),
                    competition_id = VALUES(competition_id),
                    competition_name = VALUES(competition_name),
                    competition_day = VALUES(competition_day),
                    event_date = VALUES(event_date),
                    age_group = VALUES(age_group),
                    belt_grade = VALUES(belt_grade),
                    event_format = VALUES(event_format),
                    discipline = VALUES(discipline),
                    medal = VALUES(medal),
                    outcome = VALUES(outcome),
                    result_score = VALUES(result_score)
                """,
                (
                    sid,
                    comp_id,
                    rec["source_key"],
                    rec["competition_name"],
                    rec["competition_day"],
                    rec["event_date"],
                    rec["age_group"],
                    rec["belt_grade"],
                    rec["event_format"],
                    rec["discipline"],
                    rec["medal"],
                    rec["outcome"],
                    rec["result_score"],
                ),
            )

            att_key = (sid, rec["event_date"])
            if att_key not in att_seen:
                write_cur.execute(
                    """
                    INSERT IGNORE INTO attendance (student_id, activity, attended_on)
                    VALUES (%s, 'Competition', %s)
                    """,
                    (sid, rec["event_date"]),
                )
                att_seen.add(att_key)

            write_cur.execute(
                """
                INSERT INTO achievements (student_id, title, achievement_type, achieved_on)
                VALUES (%s, %s, %s, %s)
                """,
                (
                    sid,
                    rec["achievement_title"],
                    rec["achievement_type"],
                    rec["event_date"],
                ),
            )

        conn.commit()
        cur.close()
        write_cur.close()

        return {
            "competition_id": main_comp_id,
            "competitions": 1,
            "records": len(records),
            "attendance_rows": len(att_seen),
            "matched_exact": matched_exact,
            "matched_alias": matched_alias,
            "created_students": created_students,
            "updated_belts": updated_belts,
        }
    except Exception:
        conn.rollback()
        raise
    finally:
        conn.close()


def print_summary(competitors, records, friday_date):
    print(f"Competition: {COMPETITION_TITLE}")
    print(f"Event dates: Friday={friday_date}, Saturday={friday_date + timedelta(days=1)}, Sunday={friday_date + timedelta(days=2)}")
    print(f"Competitors parsed: {len(competitors)} | Event records parsed: {len(records)}")

    by_day = Counter(r["competition_day"] for r in records)
    by_format = Counter((r["competition_day"], r["event_format"]) for r in records)
    by_outcome = Counter(r["outcome"] for r in records)
    by_medal = Counter(r["medal"] for r in records)

    print("By day & format:")
    for day in ("Friday", "Saturday", "Sunday"):
        ind_c = by_format.get((day, "IND"), 0)
        team_c = by_format.get((day, "Team"), 0)
        wins = sum(1 for r in records if r["competition_day"] == day and r["outcome"] == "Win")
        losses = sum(1 for r in records if r["competition_day"] == day and r["outcome"] == "Lose")
        print(f"  - {day:8s}: total={by_day[day]:2d} (IND={ind_c:2d}, Team={team_c:2d}) | Win={wins:2d}, Lose={losses:2d}")

    print(
        f"Overall outcomes: Win={by_outcome['Win']} "
        f"(Gold={by_medal['Gold']}, Silver={by_medal['Silver']}, Bronze={by_medal['Bronze']}) | "
        f"Lose={by_outcome['Lose']}"
    )


def main():
    parser = argparse.ArgumentParser(
        description="Validate or import the Perak Tourism International Invitation Taekwon-Do Championship 2026 (PTIITC 2026) workbook into MySQL."
    )
    parser.add_argument(
        "--file",
        type=Path,
        default=DEFAULT_WORKBOOK,
        help="Path to the competition .xlsx workbook (defaults to ..\\dataset\\competirion record.xlsx).",
    )
    parser.add_argument(
        "--friday-date",
        default=DEFAULT_FRIDAY_DATE,
        help=f"ISO date for PTIITC 2026 Friday (default: {DEFAULT_FRIDAY_DATE}; Saturday=+1d, Sunday=+2d).",
    )
    parser.add_argument(
        "--location",
        default=DEFAULT_LOCATION,
        help=f"Competition location label stored in competitions table (default: {DEFAULT_LOCATION!r}).",
    )
    parser.add_argument(
        "--export-csv",
        type=Path,
        default=None,
        help="Optional path to export the cleaned, normalized competition records as CSV.",
    )
    parser.add_argument(
        "--apply",
        action="store_true",
        help="Write validated competition records into MySQL. Without this flag, only validate.",
    )
    args = parser.parse_args()

    try:
        friday_date = date.fromisoformat(args.friday_date)
    except ValueError as error:
        parser.error(f"Invalid --friday-date {args.friday_date!r}: use YYYY-MM-DD.")
    if friday_date.weekday() != 4:
        parser.error(f"--friday-date {friday_date} is not a Friday.")

    if not args.file.is_file():
        parser.error(f"Workbook not found: {args.file}")

    try:
        competitors, records = read_competition_workbook(args.file, friday_date)
    except PermissionError:
        print(
            f"Cannot open {args.file}: file is locked (close it in Microsoft Excel and retry).",
            file=sys.stderr,
        )
        return 1

    print_summary(competitors, records, friday_date)

    if args.export_csv:
        export_clean_csv(records, args.export_csv)
        print(f"Exported cleaned CSV to: {args.export_csv}")

    if not args.apply:
        print("Dry run only. Re-run with --apply to write records into MySQL.")
        return 0

    result = import_to_mysql(records, args.location)
    print(
        f"Import committed: {result['competitions']} competitions, "
        f"{result['records']} competition records & achievement entries, "
        f"{result['attendance_rows']} competition attendance entries."
    )
    print(
        f"Student matching: {result['matched_exact']} exact, "
        f"{result['matched_alias']} alias-matched, "
        f"{len(result['created_students'])} newly created; "
        f"{result['updated_belts']} existing profiles updated with belt levels."
    )
    for code, name, belt in result["created_students"]:
        print(f"  + Created student: {code} | {name} | {belt}")
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (DatasetError, mysql.connector.Error, OSError, ValueError) as error:
        print(f"Import failed: {error}", file=sys.stderr)
        sys.exit(1)
