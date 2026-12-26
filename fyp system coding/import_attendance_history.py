import argparse
import os
import secrets
import sys
from collections import Counter
from datetime import date, datetime
from pathlib import Path

import mysql.connector
from openpyxl import load_workbook


EXPECTED_HEADERS = (
    "Student ID",
    "Student English Name",
    "Gender",
    "Date",
    "Day of Week",
    "Thursday (7:30 PM - 9:00 PM)",
    "Saturday (11:00 AM - 12:30 PM)",
    "Sunday (11:30 AM - 1:00 PM)",
    "Daily Status",
)
STATUS_VALUES = {"Present", "Absent", "Holiday"}
SESSION_WEEKDAYS = {3: "Thursday", 5: "Saturday", 6: "Sunday"}
SESSION_SLOT_INDEX = {3: 0, 5: 1, 6: 2}
DEFAULT_WORKBOOK = (
    Path(__file__).resolve().parent.parent
    / "dataset"
    / "Taekwondo_Individual_Student_Attendance_2021_2026-v3.xlsx"
)


class DatasetError(ValueError):
    pass


def workbook_rows(workbook_path):
    workbook = load_workbook(workbook_path, read_only=True, data_only=True)
    try:
        if "Individual_Student_Records" not in workbook.sheetnames:
            raise DatasetError(
                "Workbook must contain an Individual_Student_Records sheet."
            )
        sheet = workbook["Individual_Student_Records"]
        rows = sheet.iter_rows(values_only=True)
        headers = next(rows, None)
        if headers is None or tuple(headers) != EXPECTED_HEADERS:
            raise DatasetError(
                "The Individual_Student_Records headers do not match the expected "
                "attendance workbook format."
            )
        for row_number, values in enumerate(rows, start=2):
            if not any(value is not None and str(value).strip() for value in values):
                continue
            if len(values) < len(EXPECTED_HEADERS):
                raise DatasetError(f"Row {row_number}: incomplete attendance row.")

            student_code = str(values[0] or "").strip()
            full_name = str(values[1] or "").strip()
            if not student_code or len(student_code) > 50:
                raise DatasetError(
                    f"Row {row_number}: Student ID is missing or too long."
                )
            if not full_name or len(full_name) > 150:
                raise DatasetError(
                    f"Row {row_number}: Student English Name is missing or too long."
                )
            if not isinstance(values[3], (date, datetime)):
                raise DatasetError(f"Row {row_number}: Date must be an Excel date.")
            session_date = (
                values[3].date() if isinstance(values[3], datetime) else values[3]
            )
            expected_day = SESSION_WEEKDAYS.get(session_date.weekday())
            day_name = str(values[4] or "").strip()
            if expected_day is None or day_name.casefold() != expected_day.casefold():
                raise DatasetError(
                    f"Row {row_number}: Date and Day of Week do not match a "
                    "scheduled Thursday, Saturday, or Sunday session."
                )

            status = str(values[8] or "").strip().title()
            if status not in STATUS_VALUES:
                raise DatasetError(
                    f"Row {row_number}: unsupported Daily Status {status!r}."
                )
            slot_values = [str(value or "").strip().title() for value in values[5:8]]
            expected_slot = SESSION_SLOT_INDEX[session_date.weekday()]
            if slot_values[expected_slot] != status:
                raise DatasetError(
                    f"Row {row_number}: Daily Status does not match the "
                    "scheduled session column."
                )
            if any(
                value != "-"
                for index, value in enumerate(slot_values)
                if index != expected_slot
            ):
                raise DatasetError(
                    f"Row {row_number}: attendance is marked outside the "
                    "scheduled session column."
                )
            yield {
                "student_code": student_code,
                "full_name": full_name,
                "session_date": session_date,
                "status": status,
            }
    finally:
        workbook.close()


def scan_workbook(workbook_path):
    students = {}
    date_statuses = {}
    seen_records = set()
    status_counts = Counter()
    record_count = 0
    first_date = None
    last_date = None

    for record in workbook_rows(workbook_path):
        student_code = record["student_code"]
        name = record["full_name"]
        if student_code in students and students[student_code] != name:
            raise DatasetError(
                f"Student ID {student_code} has inconsistent names in the workbook."
            )
        students[student_code] = name

        session_date = record["session_date"]
        session_kind = "Holiday" if record["status"] == "Holiday" else "Active"
        if session_date not in date_statuses:
            date_statuses[session_date] = session_kind
        elif date_statuses[session_date] != session_kind:
            raise DatasetError(
                f"Holiday and active-session outcomes are mixed on {session_date}."
            )

        key = (student_code, session_date)
        if key in seen_records:
            raise DatasetError(
                f"Duplicate attendance row for {student_code} on {session_date}."
            )
        seen_records.add(key)
        status_counts[record["status"]] += 1
        record_count += 1
        first_date = session_date if first_date is None else min(first_date, session_date)
        last_date = session_date if last_date is None else max(last_date, session_date)

    if not record_count:
        raise DatasetError("The workbook contains no attendance records.")
    if len(date_statuses) == 0:
        raise DatasetError("The workbook contains no scheduled training dates.")
    if record_count != len(students) * len(date_statuses):
        raise DatasetError(
            "The workbook does not contain exactly one attendance outcome for "
            "every student and scheduled date."
        )
    if sum(date_statuses[day] != "Holiday" for day in date_statuses) == 0:
        raise DatasetError("The workbook contains no active training sessions.")
    return {
        "students": students,
        "date_statuses": date_statuses,
        "status_counts": status_counts,
        "record_count": record_count,
        "first_date": first_date,
        "last_date": last_date,
    }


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
    )


def import_workbook(workbook_path, profile):
    connection = connect_to_database()
    try:
        connection.start_transaction()
        cursor = connection.cursor(dictionary=True)
        student_codes = list(profile["students"])
        placeholders = ", ".join(["%s"] * len(student_codes))
        cursor.execute(
            "SELECT id, student_code, full_name FROM students "
            f"WHERE student_code IN ({placeholders}) FOR UPDATE",
            student_codes,
        )
        existing = {row["student_code"]: row for row in cursor.fetchall()}

        conflicts = [
            code
            for code, name in profile["students"].items()
            if code in existing and existing[code]["full_name"].strip() != name
        ]
        if conflicts:
            raise DatasetError(
                "Student-code/name conflicts found; no records were imported. "
                "Review the existing profiles before retrying."
            )

        existing_profile_count = len(existing)
        create_student = connection.cursor()
        for student_code, full_name in profile["students"].items():
            if student_code not in existing:
                create_student.execute(
                    "INSERT INTO students "
                    "(full_name, student_code, qr_token, account_status) "
                    "VALUES (%s, %s, %s, 'active')",
                    (full_name, student_code, secrets.token_hex(32)),
                )
                existing[student_code] = {"id": create_student.lastrowid}

        insert_sessions = connection.cursor()
        date_status_items = list(profile["date_statuses"].items())
        for date_chunk_start in range(0, len(date_status_items), 500):
            session_dates = [
                session_date
                for session_date, status in date_status_items[
                    date_chunk_start : date_chunk_start + 500
                ]
                if status != "Holiday"
            ]
            if session_dates:
                values = ", ".join(["(%s)"] * len(session_dates))
                insert_sessions.execute(
                    "INSERT IGNORE INTO training_sessions (session_date) VALUES "
                    + values,
                    session_dates,
                )

        insert_history = connection.cursor()
        batch = []
        imported_count = 0
        for record in workbook_rows(workbook_path):
            batch.append(
                (
                    existing[record["student_code"]]["id"],
                    record["session_date"],
                    record["status"],
                )
            )
            if len(batch) == 1000:
                insert_history.executemany(
                    "INSERT INTO attendance_history "
                    "(student_id, session_date, status) VALUES (%s, %s, %s) "
                    "ON DUPLICATE KEY UPDATE status = VALUES(status)",
                    batch,
                )
                imported_count += len(batch)
                batch.clear()
        if batch:
            insert_history.executemany(
                "INSERT INTO attendance_history "
                "(student_id, session_date, status) VALUES (%s, %s, %s) "
                "ON DUPLICATE KEY UPDATE status = VALUES(status)",
                batch,
            )
            imported_count += len(batch)

        remove_holiday_sessions = connection.cursor()
        remove_holiday_sessions.execute(
            "DELETE ts FROM training_sessions ts "
            "JOIN attendance_history h ON h.session_date = ts.session_date "
            "WHERE h.status = 'Holiday' "
            "AND NOT EXISTS ("
            "SELECT 1 FROM attendance a "
            "WHERE a.activity = 'Training' AND a.attended_on = ts.session_date"
            ")"
        )

        connection.commit()
        return len(profile["students"]) - existing_profile_count, imported_count
    except Exception:
        connection.rollback()
        raise
    finally:
        connection.close()


def main():
    parser = argparse.ArgumentParser(
        description="Validate or import the Taekwondo historical attendance workbook."
    )
    parser.add_argument(
        "--file",
        type=Path,
        default=DEFAULT_WORKBOOK,
        help="Path to the .xlsx workbook (defaults to the dataset folder).",
    )
    parser.add_argument(
        "--apply",
        action="store_true",
        help="Write validated student, session, and attendance history to MySQL.",
    )
    args = parser.parse_args()
    if not args.file.is_file():
        parser.error(f"Workbook not found: {args.file}")

    profile = scan_workbook(args.file)
    print(
        f"Validated {profile['record_count']:,} attendance rows for "
        f"{len(profile['students']):,} students, {len(profile['date_statuses']):,} "
        f"dates ({profile['first_date']} through {profile['last_date']})."
    )
    print("Status totals: " + ", ".join(
        f"{status} {profile['status_counts'][status]:,}"
        for status in ("Present", "Absent", "Holiday")
    ))
    if not args.apply:
        print("Dry run only. Re-run with --apply to import the validated records.")
        return 0

    new_profiles, imported_count = import_workbook(args.file, profile)
    print(
        f"Import committed: {new_profiles:,} new student profiles and "
        f"{imported_count:,} historical attendance rows."
    )
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (DatasetError, mysql.connector.Error, OSError, ValueError) as error:
        print(f"Attendance import failed: {error}", file=sys.stderr)
        sys.exit(1)
