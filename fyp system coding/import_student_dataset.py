import argparse
import os
import secrets
import sys
from datetime import date, datetime
from decimal import Decimal, InvalidOperation
from pathlib import Path

import mysql.connector
from openpyxl import load_workbook
from openpyxl.utils.datetime import from_excel


EXPECTED_HEADERS = {
    "student_id",
    "student_english_name",
    "age",
    "birthday",
    "gender",
    "training_duration_months",
    "total_sessions_scheduled",
    "total_sessions_attended",
    "attendance_rate",
    "recent_30d_attendance_rate",
    "late_count",
    "unexcused_absence_count",
    "consecutive_absence_max",
    "first_observed_session_date",
    "last_observed_session_date",
    "observed_session_mark_count",
    "observed_unique_session_dates",
}

FEATURE_COLUMNS = (
    "age",
    "gender",
    "training_duration_months",
    "total_sessions_scheduled",
    "total_sessions_attended",
    "attendance_rate",
    "recent_30d_attendance_rate",
    "late_count",
    "unexcused_absence_count",
    "consecutive_absence_max",
    "first_observed_session_date",
    "last_observed_session_date",
    "observed_session_mark_count",
    "observed_unique_session_dates",
)

DEFAULT_WORKBOOK = (
    Path(__file__).resolve().parent.parent
    / "dataset"
    / "500_student_dataset.xlsx"
)


class DatasetError(ValueError):
    pass


def required_text(value, field, row_number, max_length):
    text = "" if value is None else str(value).strip()
    if not text:
        raise DatasetError(f"Row {row_number}: {field} is required.")
    if len(text) > max_length:
        raise DatasetError(
            f"Row {row_number}: {field} exceeds {max_length} characters."
        )
    return text


def optional_text(value, field, row_number, max_length):
    if value is None or str(value).strip() == "":
        return None
    text = str(value).strip()
    if len(text) > max_length:
        raise DatasetError(
            f"Row {row_number}: {field} exceeds {max_length} characters."
        )
    return text


def integer_value(value, field, row_number, optional=False):
    if value is None or str(value).strip() == "":
        if optional:
            return None
        raise DatasetError(f"Row {row_number}: {field} is required.")
    try:
        number = Decimal(str(value))
    except InvalidOperation as error:
        raise DatasetError(f"Row {row_number}: {field} must be an integer.") from error
    if not number.is_finite() or number != number.to_integral_value() or number < 0:
        raise DatasetError(
            f"Row {row_number}: {field} must be a non-negative integer."
        )
    return int(number)


def decimal_value(value, field, row_number):
    if value is None or str(value).strip() == "":
        raise DatasetError(f"Row {row_number}: {field} is required.")
    try:
        number = Decimal(str(value))
    except InvalidOperation as error:
        raise DatasetError(f"Row {row_number}: {field} must be numeric.") from error
    if not number.is_finite() or number < 0:
        raise DatasetError(f"Row {row_number}: {field} must be non-negative.")
    return number


def date_value(value, field, row_number, epoch):
    if value is None or str(value).strip() == "":
        return None
    if isinstance(value, datetime):
        return value.date()
    if isinstance(value, date):
        return value
    if isinstance(value, (int, float, Decimal)):
        try:
            converted = from_excel(value, epoch)
        except (OverflowError, TypeError, ValueError) as error:
            raise DatasetError(f"Row {row_number}: invalid {field} date.") from error
        if isinstance(converted, datetime):
            return converted.date()
        if isinstance(converted, date):
            return converted
    if isinstance(value, str):
        if value.strip().casefold() == "not recorded":
            return None
        try:
            return date.fromisoformat(value.strip())
        except ValueError as error:
            raise DatasetError(
                f"Row {row_number}: {field} must be an Excel date or YYYY-MM-DD."
            ) from error
    raise DatasetError(f"Row {row_number}: invalid {field} date.")


def read_dataset(workbook_path):
    workbook = load_workbook(workbook_path, read_only=True, data_only=True)
    try:
        if "Student_Features" not in workbook.sheetnames:
            raise DatasetError("Workbook must contain a Student_Features sheet.")
        sheet = workbook["Student_Features"]
        rows = sheet.iter_rows(values_only=True)
        header_row = next(rows, None)
        if header_row is None:
            raise DatasetError("The Student_Features sheet is empty.")
        headers = [
            str(value).strip() if value is not None else ""
            for value in header_row
        ]
        if len(headers) != len(set(headers)):
            raise DatasetError("The workbook contains duplicate column headers.")
        missing_headers = EXPECTED_HEADERS.difference(headers)
        if missing_headers:
            raise DatasetError(
                "Missing workbook columns: " + ", ".join(sorted(missing_headers))
            )

        dataset = []
        seen_ids = set()
        for row_number, values in enumerate(rows, start=2):
            if not any(value is not None and str(value).strip() for value in values):
                continue
            row = dict(zip(headers, values))
            student_code = required_text(
                row.get("student_id"), "student_id", row_number, 50
            )
            if student_code in seen_ids:
                raise DatasetError(
                    f"Row {row_number}: duplicate student_id {student_code}."
                )
            seen_ids.add(student_code)
            full_name = required_text(
                row.get("student_english_name"),
                "student_english_name",
                row_number,
                150,
            )
            age = integer_value(row.get("age"), "age", row_number, optional=True)
            if age is not None and age > 150:
                raise DatasetError(f"Row {row_number}: age is outside the valid range.")
            training_duration = decimal_value(
                row.get("training_duration_months"),
                "training_duration_months",
                row_number,
            )
            attendance_rate = decimal_value(
                row.get("attendance_rate"), "attendance_rate", row_number
            )
            recent_rate = decimal_value(
                row.get("recent_30d_attendance_rate"),
                "recent_30d_attendance_rate",
                row_number,
            )
            if attendance_rate > 1 or recent_rate > 1:
                raise DatasetError(
                    f"Row {row_number}: attendance rates must be fractions between 0 and 1."
                )

            scheduled = integer_value(
                row.get("total_sessions_scheduled"),
                "total_sessions_scheduled",
                row_number,
            )
            attended = integer_value(
                row.get("total_sessions_attended"),
                "total_sessions_attended",
                row_number,
            )
            if attended > scheduled:
                raise DatasetError(
                    f"Row {row_number}: attended sessions exceed scheduled sessions."
                )

            first_date = date_value(
                row.get("first_observed_session_date"),
                "first_observed_session_date",
                row_number,
                workbook.epoch,
            )
            last_date = date_value(
                row.get("last_observed_session_date"),
                "last_observed_session_date",
                row_number,
                workbook.epoch,
            )
            if first_date and last_date and first_date > last_date:
                raise DatasetError(
                    f"Row {row_number}: first observed date is after last observed date."
                )

            dataset.append(
                {
                    "student_code": student_code,
                    "full_name": full_name,
                    "date_of_birth": date_value(
                        row.get("birthday"), "birthday", row_number, workbook.epoch
                    ),
                    "features": {
                        "age": age,
                        "gender": optional_text(
                            row.get("gender"), "gender", row_number, 20
                        ),
                        "training_duration_months": training_duration,
                        "total_sessions_scheduled": scheduled,
                        "total_sessions_attended": attended,
                        "attendance_rate": attendance_rate,
                        "recent_30d_attendance_rate": recent_rate,
                        "late_count": integer_value(
                            row.get("late_count"), "late_count", row_number
                        ),
                        "unexcused_absence_count": integer_value(
                            row.get("unexcused_absence_count"),
                            "unexcused_absence_count",
                            row_number,
                        ),
                        "consecutive_absence_max": integer_value(
                            row.get("consecutive_absence_max"),
                            "consecutive_absence_max",
                            row_number,
                        ),
                        "first_observed_session_date": first_date,
                        "last_observed_session_date": last_date,
                        "observed_session_mark_count": integer_value(
                            row.get("observed_session_mark_count"),
                            "observed_session_mark_count",
                            row_number,
                        ),
                        "observed_unique_session_dates": integer_value(
                            row.get("observed_unique_session_dates"),
                            "observed_unique_session_dates",
                            row_number,
                        ),
                    },
                }
            )
        if not dataset:
            raise DatasetError("The workbook contains no student data rows.")
        return dataset
    finally:
        workbook.close()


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


def import_dataset(dataset):
    connection = connect_to_database()
    try:
        connection.start_transaction()
        cursor = connection.cursor(dictionary=True)
        codes = [record["student_code"] for record in dataset]
        placeholders = ", ".join(["%s"] * len(codes))
        cursor.execute(
            "SELECT id, student_code, full_name FROM students "
            f"WHERE student_code IN ({placeholders}) FOR UPDATE",
            codes,
        )
        existing = {row["student_code"]: row for row in cursor.fetchall()}

        conflicting_names = [
            record["student_code"]
            for record in dataset
            if record["student_code"] in existing
            and existing[record["student_code"]]["full_name"].strip()
            != record["full_name"]
        ]
        if conflicting_names:
            raise DatasetError(
                "Student-code/name conflicts found; no records were imported. "
                "Review the existing profiles before retrying."
            )

        insert_student = connection.cursor()
        insert_student_sql = (
            "INSERT INTO students "
            "(full_name, student_code, date_of_birth, qr_token, account_status) "
            "VALUES (%s, %s, %s, %s, 'active')"
        )
        new_profile_count = 0
        for record in dataset:
            if record["student_code"] not in existing:
                insert_student.execute(
                    insert_student_sql,
                    (
                        record["full_name"],
                        record["student_code"],
                        record["date_of_birth"],
                        secrets.token_hex(32),
                    ),
                )
                existing[record["student_code"]] = {
                    "id": insert_student.lastrowid,
                    "student_code": record["student_code"],
                    "full_name": record["full_name"],
                }
                new_profile_count += 1

        feature_sql = (
            "INSERT INTO student_dataset_features "
            "(student_id, "
            + ", ".join(FEATURE_COLUMNS)
            + ") VALUES ("
            + ", ".join(["%s"] * (len(FEATURE_COLUMNS) + 1))
            + ") ON DUPLICATE KEY UPDATE "
            + ", ".join(
                f"{column} = VALUES({column})" for column in FEATURE_COLUMNS
            )
        )
        upsert_features = connection.cursor()
        for record in dataset:
            values = [existing[record["student_code"]]["id"]]
            values.extend(record["features"][column] for column in FEATURE_COLUMNS)
            upsert_features.execute(feature_sql, values)

        connection.commit()
        return new_profile_count, len(dataset)
    except Exception:
        connection.rollback()
        raise
    finally:
        connection.close()


def main():
    parser = argparse.ArgumentParser(
        description="Validate or import the student feature workbook into MySQL."
    )
    parser.add_argument(
        "--file",
        type=Path,
        default=DEFAULT_WORKBOOK,
        help="Path to the .xlsx workbook (defaults to the project dataset folder).",
    )
    parser.add_argument(
        "--apply",
        action="store_true",
        help="Write the validated data to MySQL. Without this flag, only validate.",
    )
    args = parser.parse_args()

    if not args.file.is_file():
        parser.error(f"Workbook not found: {args.file}")

    dataset = read_dataset(args.file)
    print(f"Validated {len(dataset)} student rows from {args.file.name}.")
    print(
        f"{sum(record['features']['age'] is None for record in dataset)} rows "
        "have no age value; those ages will remain NULL."
    )
    print("No Low/Medium/High outcome labels are present in this workbook.")
    if not args.apply:
        print("Dry run only. Re-run with --apply to write the records to MySQL.")
        return 0

    new_profile_count, imported_count = import_dataset(dataset)
    print(
        f"Import committed: {imported_count} feature snapshots; "
        f"{new_profile_count} new student profiles created."
    )
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (DatasetError, mysql.connector.Error, OSError, ValueError) as error:
        print(f"Import failed: {error}", file=sys.stderr)
        sys.exit(1)
