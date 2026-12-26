#!/usr/bin/env python3
"""
Taekwondo-Specific Stacked Decision Tree + Random Forest Performance Pipeline
for the ITF Taekwondo Student Management System (Model Version 3).

Architecture:
  Stage 1 — Four Domain Specialist CART Decision Trees (Gini Impurity):
    1. Attendance Decision Tree:
         - attended_sessions          : valid/eligible sessions actually attended in period
         - eligible_sessions          : expected/eligible sessions in period (clear denominator)
         - attendance_rate            : independently calculated as (attended_sessions / eligible_sessions) * 100
         - recent_30d_attendance_rate : student's last-30-day attendance momentum (%)
         - max_consecutive_absences   : longest consecutive missed-session streak in period
         (+ optional context period_length, training_type_code when consistently recorded)
    2. Competition Decision Tree:
         - competition_count        : total verified competitions attended (podiums + losses)
         - competition_wins         : podium finishes (Gold + Silver + Bronze)
         - competition_losses       : attended competition but lost / no medal
         - competition_win_rate     : (competition_wins / competition_count) * 100
         - competition_outcome      : best standardized placement (0=None, 1=Participant/Lost, 2=Bronze, 3=Silver, 4=Gold)
         - competition_result_score : weighted medal points (Gold=3, Silver=2, Bronze=1, Loss=0)
    3. Achievement Decision Tree:
         - achievement_count         : earned achievements only (excludes Competition Participant / No Medal losses)
         - achievement_type_code     : highest earned tier (0=None, 1=General, 2=Bronze, 3=Silver, 4=Gold)
         - gold_count, silver_count, bronze_count, general_achievement_count
    4. Belt Progression Decision Tree:
         - current_belt_rank  : ITF ordinal encoding (0=Unassigned, 1=White 10th Gup .. 19=Black 9th Dan)
         - previous_belt_rank : ordinal belt rank prior to period
         - belt_change        : ordinal promotion steps during period (max(0, current - previous))
         - belt_progression   : count of passed belt gradings in period
         - grading_attempts   : total dated grading attempts (Passed + Failed + Absent)
         - grading_pass_rate  : (belt_progression / grading_attempts) * 100

  Context (included ONLY if recorded consistently: >= 90% non-null coverage AND >= 2 distinct values):
    - period_length      : duration of observation/reporting period in days
    - training_type_code : dominant session type (0=Regular, 1=Online, 2=Special)

  Stage 2 — 101-Tree Random Forest Classifier:
    - Trained on leak-free Stratified 5-Fold Out-of-Fold (OOF) expected scores
      (0.00-2.00 = 0*P(Low) + 1*P(Medium) + 2*P(High)) from the 4 specialist
      Decision Trees (+ active context features).
    - Exports portable JSON to models/performance_rf_model.json directly executable
      by PHP (random_forest.php).
"""

import argparse
import json
import math
import os
import random
import re
import sys
from collections import Counter
from datetime import date, datetime, timedelta, timezone
from pathlib import Path

MODEL_VERSION = 3
CLASSES = ["Low", "Medium", "High"]
LEVEL_TO_INT = {"Low": 0, "Medium": 1, "High": 2}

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

SPECIALIST_DOMAINS = {
    "attendance": {
        "label": "Attendance Decision Tree",
        "meta_feature": "attendance_dt",
        "features": [
            "attended_sessions",
            "eligible_sessions",
            "attendance_rate",
            "recent_30d_attendance_rate",
            "max_consecutive_absences",
        ],
    },
    "competition": {
        "label": "Competition Decision Tree",
        "meta_feature": "competition_dt",
        "features": [
            "competition_count",
            "competition_wins",
            "competition_losses",
            "competition_win_rate",
            "competition_outcome",
            "competition_result_score",
        ],
    },
    "achievement": {
        "label": "Achievement Decision Tree",
        "meta_feature": "achievement_dt",
        "features": [
            "achievement_count",
            "achievement_type_code",
            "gold_count",
            "silver_count",
            "bronze_count",
            "general_achievement_count",
        ],
    },
    "belt": {
        "label": "Belt Progression Decision Tree",
        "meta_feature": "belt_dt",
        "features": [
            "current_belt_rank",
            "previous_belt_rank",
            "belt_change",
            "belt_progression",
            "grading_attempts",
            "grading_pass_rate",
        ],
    },
}

CONTEXT_FEATURES = ["period_length", "training_type_code"]
CONTEXT_MIN_COVERAGE = 0.90

FEATURES = [
    "attended_sessions",
    "eligible_sessions",
    "attendance_rate",
    "recent_30d_attendance_rate",
    "max_consecutive_absences",
    "competition_count",
    "competition_wins",
    "competition_losses",
    "competition_win_rate",
    "competition_outcome",
    "competition_result_score",
    "achievement_count",
    "achievement_type_code",
    "gold_count",
    "silver_count",
    "bronze_count",
    "general_achievement_count",
    "current_belt_rank",
    "previous_belt_rank",
    "belt_change",
    "belt_progression",
    "grading_attempts",
    "grading_pass_rate",
]

N_ESTIMATORS = 101
MAX_DEPTH = 8
SPECIALIST_MAX_DEPTH = 5
MIN_SAMPLES_SPLIT = 4
MIN_SAMPLES_LEAF = 2
MIN_TRAINING_SAMPLES = 30
MIN_SAMPLES_PER_LEVEL = 5

MODEL_OUTPUT_PATH = Path(__file__).resolve().parent / "models" / "performance_rf_model.json"

try:
    from sklearn.ensemble import RandomForestClassifier
    from sklearn.tree import DecisionTreeClassifier
    from sklearn.metrics import accuracy_score
    from sklearn.model_selection import StratifiedKFold, train_test_split
    import numpy as np

    HAS_SKLEARN = True
except ImportError:
    HAS_SKLEARN = False


def belt_level_to_rank(belt_level):
    normalized = str(belt_level or "").strip()
    if not normalized:
        return 0
    for idx, label in enumerate(BELT_LEVELS, start=1):
        if label.lower() == normalized.lower():
            return idx
    lower = normalized.lower()
    if "white" in lower:
        return 1
    if "yellow tip" in lower:
        return 2
    if "yellow" in lower:
        return 3
    if "green tip" in lower:
        return 4
    if "green" in lower:
        return 5
    if "blue tip" in lower:
        return 6
    if "blue" in lower:
        return 7
    if "red tip" in lower:
        return 8
    if "red" in lower:
        return 9
    if "black tip" in lower:
        return 10
    dan_match = re.search(r"(\d+)\s*(?:st|nd|rd|th)?\s*dan", lower)
    if dan_match:
        return min(19, 10 + max(1, int(dan_match.group(1))))
    if "black" in lower:
        return 11
    return 0


def training_type_to_code(training_type):
    normalized = str(training_type or "").strip().lower()
    if not normalized:
        return None
    mapping = {"regular": 0, "online": 1, "special": 2}
    return mapping.get(normalized)


def calculate_attendance_rate(attended_sessions, eligible_sessions):
    if eligible_sessions <= 0:
        return 0.0
    clamped = max(0.0, min(float(attended_sessions), float(eligible_sessions)))
    return round((clamped / float(eligible_sessions)) * 100.0, 2)


def normalize_feature_vector(raw):
    # 1. Attendance
    attended = max(0.0, float(raw.get("attended_sessions") or 0.0))
    eligible = max(0.0, float(raw.get("eligible_sessions") or 0.0))
    if eligible > 0.0:
        attendance_rate = calculate_attendance_rate(attended, eligible)
    else:
        attendance_rate = round(max(0.0, min(100.0, float(raw.get("attendance_rate") or 0.0))), 2)
    recent_30d_rate = (
        round(max(0.0, min(100.0, float(raw["recent_30d_attendance_rate"]))), 2)
        if raw.get("recent_30d_attendance_rate") is not None
        else attendance_rate
    )
    max_consec_absences = max(0, int(raw.get("max_consecutive_absences") or 0))

    # 2. Achievements (earned awards only; excludes competition losses)
    gold_count = max(0, int(raw.get("gold_count") or 0))
    silver_count = max(0, int(raw.get("silver_count") or 0))
    bronze_count = max(0, int(raw.get("bronze_count") or 0))
    medal_count = gold_count + silver_count + bronze_count
    general_ach_count = (
        max(0, int(raw["general_achievement_count"]))
        if raw.get("general_achievement_count") is not None
        else max(0, int(raw.get("achievement_count") or medal_count) - medal_count)
    )
    achievement_count = (
        max(medal_count, int(raw["achievement_count"]))
        if raw.get("achievement_count") is not None
        else (medal_count + general_ach_count)
    )
    if raw.get("achievement_type_code") is not None:
        achievement_type_code = max(0, min(4, int(raw["achievement_type_code"])))
    elif gold_count > 0:
        achievement_type_code = 4
    elif silver_count > 0:
        achievement_type_code = 3
    elif bronze_count > 0:
        achievement_type_code = 2
    elif achievement_count > 0:
        achievement_type_code = 1
    else:
        achievement_type_code = 0

    # 3. Competition (explicit wins + losses / participated without medal)
    competition_wins = (
        max(0, int(raw["competition_wins"]))
        if raw.get("competition_wins") is not None
        else medal_count
    )
    competition_losses = (
        max(0, int(raw["competition_losses"]))
        if raw.get("competition_losses") is not None
        else max(0, int(raw.get("competition_count") or 0) - competition_wins)
    )
    competition_count = max(
        int(raw.get("competition_count") or 0),
        competition_wins + competition_losses,
    )
    if competition_count > (competition_wins + competition_losses):
        competition_losses = competition_count - competition_wins
    competition_win_rate = (
        round((competition_wins / competition_count) * 100.0, 2)
        if competition_count > 0
        else 0.0
    )
    competition_result_score = (
        max(0, int(raw["competition_result_score"]))
        if raw.get("competition_result_score") is not None
        else (gold_count * 3 + silver_count * 2 + bronze_count * 1)
    )
    if raw.get("competition_outcome") is not None:
        competition_outcome = max(0, min(4, int(raw["competition_outcome"])))
        if competition_outcome == 0 and competition_count > 0:
            competition_outcome = 1
    elif gold_count > 0 or competition_result_score >= 3:
        competition_outcome = 4
    elif silver_count > 0 or competition_result_score == 2:
        competition_outcome = 3
    elif bronze_count > 0 or competition_result_score == 1:
        competition_outcome = 2
    elif competition_count > 0:
        competition_outcome = 1
    else:
        competition_outcome = 0

    # 4. Belt Progression (ITF ordinal + grading pass rate)
    if raw.get("current_belt_rank") is not None:
        current_belt_rank = max(0, min(19, int(raw["current_belt_rank"])))
    elif raw.get("current_belt"):
        current_belt_rank = belt_level_to_rank(raw["current_belt"])
    else:
        current_belt_rank = 0

    if raw.get("previous_belt_rank") is not None:
        previous_belt_rank = max(0, min(19, int(raw["previous_belt_rank"])))
    elif raw.get("previous_belt"):
        previous_belt_rank = belt_level_to_rank(raw["previous_belt"])
    else:
        previous_belt_rank = max(0, current_belt_rank - max(0, int(raw.get("belt_progression") or 0)))

    if raw.get("belt_change") is not None:
        belt_change = max(0, int(raw["belt_change"]))
    else:
        belt_change = max(0, current_belt_rank - previous_belt_rank)
        if belt_change == 0 and int(raw.get("belt_progression") or 0) > 0 and current_belt_rank == 0:
            belt_change = int(raw["belt_progression"])

    belt_progression = (
        max(0, int(raw["belt_progression"]))
        if raw.get("belt_progression") is not None
        else belt_change
    )
    grading_attempts = (
        max(belt_progression, int(raw["grading_attempts"]))
        if raw.get("grading_attempts") is not None
        else belt_progression
    )
    grading_pass_rate = (
        round((belt_progression / grading_attempts) * 100.0, 2)
        if grading_attempts > 0
        else 0.0
    )

    # 5. Optional Context
    period_length = None
    if raw.get("period_length") not in (None, "") and float(raw["period_length"]) > 0:
        period_length = float(int(raw["period_length"]))

    training_type_code = None
    if raw.get("training_type_code") not in (None, ""):
        training_type_code = float(max(0, min(2, int(raw["training_type_code"]))))
    elif raw.get("training_type"):
        code = training_type_to_code(raw["training_type"])
        training_type_code = float(code) if code is not None else None

    return {
        "attended_sessions": attended,
        "eligible_sessions": eligible,
        "attendance_rate": attendance_rate,
        "recent_30d_attendance_rate": recent_30d_rate,
        "max_consecutive_absences": float(max_consec_absences),
        "competition_count": float(competition_count),
        "competition_wins": float(competition_wins),
        "competition_losses": float(competition_losses),
        "competition_win_rate": competition_win_rate,
        "competition_outcome": float(competition_outcome),
        "competition_result_score": float(competition_result_score),
        "achievement_count": float(achievement_count),
        "achievement_type_code": float(achievement_type_code),
        "gold_count": float(gold_count),
        "silver_count": float(silver_count),
        "bronze_count": float(bronze_count),
        "general_achievement_count": float(general_ach_count),
        "current_belt_rank": float(current_belt_rank),
        "previous_belt_rank": float(previous_belt_rank),
        "belt_change": float(belt_change),
        "belt_progression": float(belt_progression),
        "grading_attempts": float(grading_attempts),
        "grading_pass_rate": grading_pass_rate,
        "period_length": period_length,
        "training_type_code": training_type_code,
    }


def select_consistent_context_features(rows):
    """Include context features ONLY when >= 90% populated AND having >= 2 distinct values."""
    total = len(rows)
    if total == 0:
        return [], {}
    active = []
    defaults = {}
    for ctx_feat in CONTEXT_FEATURES:
        vals = [
            float(r["features"][ctx_feat])
            for r in rows
            if r["features"].get(ctx_feat) is not None
        ]
        if (len(vals) / total) >= CONTEXT_MIN_COVERAGE and len(set(vals)) >= 2:
            active.append(ctx_feat)
            vals.sort()
            defaults[ctx_feat] = vals[len(vals) // 2]
    return active, defaults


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
    import mysql.connector

    local = local_db_settings()
    return mysql.connector.connect(
        host=os.getenv("TAEKWONDO_DB_HOST") or local.get("host", "127.0.0.1"),
        port=int(os.getenv("TAEKWONDO_DB_PORT") or local.get("port", "3306")),
        database=os.getenv("TAEKWONDO_DB_NAME") or local.get("name", "taekwondo_management"),
        user=os.getenv("TAEKWONDO_DB_USER") or local.get("user", "root"),
        password=os.getenv("TAEKWONDO_DB_PASS") if "TAEKWONDO_DB_PASS" in os.environ else local.get("pass", ""),
    )


def compute_domain_scores_py(raw_feat):
    f = normalize_feature_vector(raw_feat)
    att_base = min(100.0, max(0.0, float(f["attendance_rate"])))
    att_recent = min(100.0, max(0.0, float(f["recent_30d_attendance_rate"])))
    max_abs = int(f["max_consecutive_absences"])
    streak_pen = min(14.0, max(0.0, (max_abs - 3.0) * 2.5))
    att_score = round(max(0.0, min(100.0, att_base * 0.72 + att_recent * 0.28 - streak_pen)), 1)

    has_comp = float(f["competition_count"]) > 0
    comp_score = (
        round(
            min(
                100.0,
                f["competition_count"] * 10.0
                + f["competition_outcome"] * 14.0
                + f["competition_win_rate"] * 0.28
                + f["competition_result_score"] * 2.0,
            ),
            1,
        )
        if has_comp
        else 0.0
    )

    has_ach = float(f["achievement_count"]) > 0
    ach_score = (
        round(
            min(
                100.0,
                f["achievement_count"] * 14.0
                + f["achievement_type_code"] * 15.0
                + f["gold_count"] * 8.0
                + f["silver_count"] * 5.0
                + f["bronze_count"] * 3.0,
            ),
            1,
        )
        if has_ach
        else 0.0
    )

    has_belt_activity = float(f["belt_change"]) > 0 or float(f["grading_attempts"]) > 0
    has_belt = float(f["current_belt_rank"]) > 0 or has_belt_activity
    if has_belt:
        rank_base = min(70.0, 28.0 + f["current_belt_rank"] * 3.8) if f["current_belt_rank"] > 0 else 0.0
        promo_bonus = f["belt_change"] * 18.0 + (f["grading_pass_rate"] * 0.25 if f["grading_attempts"] > 0 else 0.0)
        belt_score = round(min(100.0, rank_base + promo_bonus), 1)
    else:
        belt_score = 0.0

    total_w = 0.55
    weighted = att_score * 0.55
    if has_belt:
        belt_w = 0.22 if has_belt_activity else 0.15
        weighted += belt_score * belt_w
        total_w += belt_w
    if has_comp:
        weighted += comp_score * 0.15
        total_w += 0.15
    if has_ach:
        weighted += ach_score * 0.15
        total_w += 0.15
    multi_bonus = (3.5 if has_comp else 0.0) + (3.5 if has_ach else 0.0) + (4.0 if f["belt_change"] > 0 else 0.0)
    composite = round(min(100.0, max(0.0, (weighted / total_w) + multi_bonus)), 1)
    return {
        "attendance": att_score,
        "competition": comp_score,
        "achievement": ach_score,
        "belt": belt_score,
        "composite": composite,
    }


def suggest_rubric_level(raw_feat):
    scores = compute_domain_scores_py(raw_feat)
    final_score = scores["composite"]
    if final_score >= 76.0:
        return "High"
    if final_score >= 62.0:
        return "Medium"
    return "Low"


def fetch_assessments_from_db(conn):
    cursor = conn.cursor(dictionary=True)
    cursor.execute("SHOW COLUMNS FROM performance_assessments")
    existing_cols = {row["Field"] for row in cursor.fetchall()}

    desired_cols = [
        "period_length",
        "training_type",
        "attended_sessions",
        "eligible_sessions",
        "attendance_rate",
        "recent_30d_attendance_rate",
        "max_consecutive_absences",
        "competition_count",
        "competition_wins",
        "competition_losses",
        "competition_win_rate",
        "competition_outcome",
        "competition_result_score",
        "achievement_count",
        "achievement_type_code",
        "gold_count",
        "silver_count",
        "bronze_count",
        "general_achievement_count",
        "current_belt",
        "previous_belt",
        "current_belt_rank",
        "previous_belt_rank",
        "belt_change",
        "belt_progression",
        "grading_attempts",
        "grading_pass_rate",
    ]
    select_parts = [col for col in desired_cols if col in existing_cols]
    select_parts.append("actual_level AS label")
    cursor.execute(f"SELECT {', '.join(select_parts)} FROM performance_assessments ORDER BY id")

    rows = []
    for row in cursor.fetchall():
        label = str(row["label"])
        if label not in CLASSES:
            continue
        rows.append(
            {
                "features": normalize_feature_vector(row),
                "label": label,
            }
        )
    cursor.close()
    return rows


def fetch_active_student_features_from_db(conn, as_of=None, period_days=90):
    as_of_date = date.fromisoformat(as_of) if isinstance(as_of, str) else (as_of or date.today())
    as_of_str = as_of_date.isoformat()
    period_start_date = (as_of_date - timedelta(days=max(1, period_days) - 1)) if period_days > 0 else date(2021, 1, 1)
    recent_30d_start = (as_of_date - timedelta(days=29)).isoformat()

    cursor = conn.cursor(dictionary=True)
    cursor.execute("SHOW COLUMNS FROM training_sessions LIKE 'training_type'")
    has_training_type = cursor.fetchone() is not None
    cursor.execute("SHOW COLUMNS FROM belt_gradings LIKE 'previous_belt'")
    has_prev_belt = cursor.fetchone() is not None

    # Cap attendance window at latest date with any recorded training attendance
    # so unlogged future/holiday sessions do not create false consecutive absences.
    cursor.execute(
        """
        SELECT GREATEST(
            COALESCE((SELECT MAX(session_date) FROM attendance_history WHERE session_date <= %s AND status IN ('Present', 'Absent')), '1900-01-01'),
            COALESCE((SELECT MAX(attended_on) FROM attendance WHERE activity = 'Training' AND attended_on <= %s), '1900-01-01')
        ) AS latest_recorded
        """,
        (as_of_str, as_of_str),
    )
    latest_rec_row = cursor.fetchone()
    latest_rec_val = latest_rec_row["latest_recorded"] if latest_rec_row else None
    latest_rec_str = latest_rec_val.isoformat() if hasattr(latest_rec_val, "isoformat") else str(latest_rec_val or "")
    attendance_end_str = (
        latest_rec_str
        if (latest_rec_str and latest_rec_str > "1900-01-01" and latest_rec_str < as_of_str)
        else as_of_str
    )
    recent_30d_start = (date.fromisoformat(attendance_end_str) - timedelta(days=29)).isoformat()

    cursor.execute(
        """
        SELECT s.id, s.full_name, s.student_code, s.belt_level, DATE(s.created_at) AS created_date,
               sdf.total_sessions_scheduled, sdf.total_sessions_attended,
               sdf.attendance_rate AS dataset_attendance_rate,
               sdf.recent_30d_attendance_rate AS dataset_recent_30d,
               sdf.consecutive_absence_max AS dataset_consec_abs,
               sdf.first_observed_session_date
        FROM students s
        LEFT JOIN student_dataset_features sdf ON sdf.student_id = s.id
        WHERE s.account_status = 'active'
        ORDER BY s.full_name
        """
    )
    students = cursor.fetchall()

    results = []
    for stu in students:
        sid = int(stu["id"])

        cursor.execute(
            """
            SELECT MIN(dt) AS earliest_date FROM (
                SELECT MIN(session_date) AS dt FROM attendance_history WHERE student_id = %s AND status IN ('Present', 'Absent')
                UNION ALL
                SELECT MIN(attended_on) AS dt FROM attendance WHERE student_id = %s AND activity = 'Training'
            ) t
            """,
            (sid, sid),
        )
        earliest_row = cursor.fetchone()
        earliest_att = earliest_row["earliest_date"] if earliest_row else None
        candidates = [d for d in (earliest_att, stu.get("first_observed_session_date"), stu.get("created_date")) if d is not None]
        student_start = min(candidates) if candidates else period_start_date
        effective_start = max(student_start, period_start_date) if period_days > 0 else student_start
        if effective_start > as_of_date:
            effective_start = as_of_date
        eff_start_str = effective_start.isoformat()
        actual_period_length = max(1, (as_of_date - effective_start).days + 1)

        # Eligible sessions & per-session attendance status within [effective_start, as_of_date]
        cursor.execute(
            """
            SELECT ts.session_date,
                   CASE WHEN combined.status = 'Present' THEN 'Present' ELSE 'Absent' END AS status
            FROM training_sessions ts
            LEFT JOIN (
                SELECT h.student_id, h.session_date,
                       CASE WHEN a.id IS NULL THEN h.status ELSE 'Present' END AS status
                FROM attendance_history h
                LEFT JOIN attendance a
                  ON a.student_id = h.student_id
                 AND a.activity = 'Training'
                 AND a.attended_on = h.session_date
                WHERE h.student_id = %s AND h.status IN ('Present', 'Absent')
                UNION ALL
                SELECT a.student_id, a.attended_on AS session_date, 'Present' AS status
                FROM attendance a
                WHERE a.student_id = %s AND a.activity = 'Training'
                  AND NOT EXISTS (
                      SELECT 1 FROM attendance_history h
                      WHERE h.student_id = a.student_id
                        AND h.session_date = a.attended_on
                  )
            ) combined ON combined.session_date = ts.session_date
            WHERE ts.session_date BETWEEN %s AND %s
            ORDER BY ts.session_date ASC
            """,
            (sid, sid, eff_start_str, attendance_end_str),
        )
        session_rows = cursor.fetchall()
        eligible_sessions = len(session_rows)
        attended_sessions = sum(1 for r in session_rows if r["status"] == "Present")

        # Max consecutive absences & recent 30-day attendance rate
        max_consec_absences = 0
        cur_streak = 0
        recent_elig = 0
        recent_pres = 0
        for r in session_rows:
            is_pres = r["status"] == "Present"
            if is_pres:
                cur_streak = 0
            else:
                cur_streak += 1
                if cur_streak > max_consec_absences:
                    max_consec_absences = cur_streak
            if r["session_date"].isoformat() >= recent_30d_start:
                recent_elig += 1
                if is_pres:
                    recent_pres += 1

        attendance_rate = calculate_attendance_rate(attended_sessions, eligible_sessions)
        recent_30d_rate = (
            calculate_attendance_rate(recent_pres, recent_elig) if recent_elig > 0 else attendance_rate
        )

        if attended_sessions == 0 and stu.get("total_sessions_scheduled"):
            ds_sched = int(stu["total_sessions_scheduled"] or 0)
            ds_att = int(stu["total_sessions_attended"] or 0)
            if ds_sched > 0 and ds_att > 0:
                eligible_sessions = ds_sched
                attended_sessions = min(ds_att, ds_sched)
                attendance_rate = calculate_attendance_rate(attended_sessions, eligible_sessions)
                if stu.get("dataset_recent_30d") is not None:
                    recent_30d_rate = round(float(stu["dataset_recent_30d"]) * 100.0, 2)
                if stu.get("dataset_consec_abs") is not None:
                    max_consec_absences = int(stu["dataset_consec_abs"])
        elif eligible_sessions == 0 and stu.get("dataset_attendance_rate") is not None:
            attendance_rate = round(float(stu["dataset_attendance_rate"]) * 100.0, 2)
            recent_30d_rate = (
                round(float(stu["dataset_recent_30d"]) * 100.0, 2)
                if stu.get("dataset_recent_30d") is not None
                else attendance_rate
            )
            max_consec_absences = int(stu.get("dataset_consec_abs") or 0)

        # Dominant training_type in period
        dominant_training_type = "Regular"
        if has_training_type:
            cursor.execute(
                """
                SELECT training_type, COUNT(*) AS cnt
                FROM training_sessions
                WHERE session_date BETWEEN %s AND %s
                GROUP BY training_type
                ORDER BY cnt DESC
                LIMIT 1
                """,
                (eff_start_str, as_of_str),
            )
            tt_row = cursor.fetchone()
            if tt_row and tt_row.get("training_type"):
                dominant_training_type = str(tt_row["training_type"])

        # Competition attendance dates
        cursor.execute(
            """
            SELECT DISTINCT attended_on
            FROM attendance
            WHERE student_id = %s AND activity = 'Competition'
              AND attended_on BETWEEN %s AND %s
            """,
            (sid, eff_start_str, as_of_str),
        )
        comp_att_dates = {row["attended_on"] for row in cursor.fetchall()}

        # Achievements & competition result breakdown (separating medals, general awards, and competition losses)
        cursor.execute(
            """
            SELECT title, achievement_type, achieved_on
            FROM achievements
            WHERE student_id = %s AND achieved_on IS NOT NULL
              AND achieved_on BETWEEN %s AND %s
            """,
            (sid, eff_start_str, as_of_str),
        )
        ach_rows = cursor.fetchall()
        gold_count = 0
        silver_count = 0
        bronze_count = 0
        general_ach_count = 0
        loss_records = 0
        comp_result_dates = set()
        for ar in ach_rows:
            atype = str(ar.get("achievement_type") or "").strip().lower()
            title = str(ar.get("title") or "").strip().lower()
            if atype in ("competition participant (no medal)", "participant (no medal)", "competition participant", "lost", "did not place") or "no medal" in atype:
                loss_records += 1
                comp_result_dates.add(ar["achieved_on"])
            elif atype in ("champion (gold)", "gold", "champion") or "gold" in title or "champion" in title:
                gold_count += 1
                comp_result_dates.add(ar["achieved_on"])
            elif atype in ("first runner-up (silver)", "silver", "first runner-up") or "silver" in title or "first runner-up" in title:
                silver_count += 1
                comp_result_dates.add(ar["achieved_on"])
            elif atype in ("second runner-up (bronze)", "bronze", "second runner-up") or "bronze" in title or "second runner-up" in title:
                bronze_count += 1
                comp_result_dates.add(ar["achieved_on"])
            else:
                general_ach_count += 1

        competition_wins = gold_count + silver_count + bronze_count
        # Total competitions = max of distinct competition dates across attendance & result rows vs total result records
        unmatched_att_losses = len(comp_att_dates - comp_result_dates)
        competition_losses = loss_records + unmatched_att_losses
        competition_count = competition_wins + competition_losses
        competition_win_rate = round((competition_wins / competition_count) * 100.0, 2) if competition_count > 0 else 0.0
        competition_result_score = gold_count * 3 + silver_count * 2 + bronze_count * 1

        # Earned achievements ONLY (excludes Competition Participant / No Medal losses)
        achievement_count = competition_wins + general_ach_count

        if gold_count > 0:
            achievement_type_code = 4
            competition_outcome = 4
        elif silver_count > 0:
            achievement_type_code = 3
            competition_outcome = 3
        elif bronze_count > 0:
            achievement_type_code = 2
            competition_outcome = 2
        else:
            achievement_type_code = 1 if general_ach_count > 0 else 0
            competition_outcome = 1 if competition_count > 0 else 0

        # Belt progression + grading attempts & pass rate
        prev_col_sql = "previous_belt," if has_prev_belt else "NULL AS previous_belt,"
        cursor.execute(
            f"""
            SELECT {prev_col_sql} belt_level, grading_date, result
            FROM belt_gradings
            WHERE student_id = %s AND grading_date IS NOT NULL
              AND grading_date <= %s
            ORDER BY grading_date ASC, id ASC
            """,
            (sid, as_of_str),
        )
        all_gradings = cursor.fetchall()
        period_attempts = [g for g in all_gradings if g["grading_date"] >= effective_start]
        grading_attempts = len(period_attempts)
        passed_gradings = [g for g in all_gradings if str(g.get("result") or "").strip().lower() in ("pass", "passed")]
        period_passed = [g for g in passed_gradings if g["grading_date"] >= effective_start]
        prior_passed = [g for g in passed_gradings if g["grading_date"] < effective_start]
        belt_progression = len(period_passed)
        grading_pass_rate = round((belt_progression / grading_attempts) * 100.0, 2) if grading_attempts > 0 else 0.0

        current_belt = (
            period_passed[-1]["belt_level"]
            if period_passed
            else (prior_passed[-1]["belt_level"] if prior_passed else stu.get("belt_level"))
        )
        if period_passed and period_passed[0].get("previous_belt"):
            previous_belt = period_passed[0]["previous_belt"]
        elif prior_passed:
            previous_belt = prior_passed[-1]["belt_level"]
        else:
            previous_belt = current_belt if belt_progression == 0 else None

        current_belt_rank = belt_level_to_rank(current_belt)
        if previous_belt:
            previous_belt_rank = belt_level_to_rank(previous_belt)
        elif belt_progression > 0 and current_belt_rank > 0:
            previous_belt_rank = max(0, current_belt_rank - belt_progression)
        else:
            previous_belt_rank = current_belt_rank

        belt_change = max(0, current_belt_rank - previous_belt_rank)
        if belt_change == 0 and belt_progression > 0 and current_belt_rank == 0:
            belt_change = belt_progression

        raw_features = {
            "attended_sessions": attended_sessions,
            "eligible_sessions": eligible_sessions,
            "attendance_rate": attendance_rate,
            "recent_30d_attendance_rate": recent_30d_rate,
            "max_consecutive_absences": max_consec_absences,
            "competition_count": competition_count,
            "competition_wins": competition_wins,
            "competition_losses": competition_losses,
            "competition_win_rate": competition_win_rate,
            "competition_outcome": competition_outcome,
            "competition_result_score": competition_result_score,
            "achievement_count": achievement_count,
            "achievement_type_code": achievement_type_code,
            "gold_count": gold_count,
            "silver_count": silver_count,
            "bronze_count": bronze_count,
            "general_achievement_count": general_ach_count,
            "current_belt": current_belt,
            "previous_belt": previous_belt,
            "current_belt_rank": current_belt_rank,
            "previous_belt_rank": previous_belt_rank,
            "belt_change": belt_change,
            "belt_progression": belt_progression,
            "grading_attempts": grading_attempts,
            "grading_pass_rate": grading_pass_rate,
            "period_length": actual_period_length,
            "training_type": dominant_training_type,
        }
        results.append(
            {
                "id": sid,
                "full_name": stu["full_name"],
                "student_code": stu["student_code"],
                "current_belt": current_belt,
                "previous_belt": previous_belt,
                "training_type": dominant_training_type,
                "period_length": actual_period_length,
                "features": normalize_feature_vector(raw_features),
            }
        )
    cursor.close()
    return results


def export_sklearn_tree(tree_estimator, feature_names, class_names):
    tree_ = tree_estimator.tree_

    def recurse(node_id):
        feature_idx = int(tree_.feature[node_id])
        if feature_idx >= 0:
            return {
                "feature": feature_names[feature_idx],
                "threshold": round(float(tree_.threshold[node_id]), 6),
                "left": recurse(int(tree_.children_left[node_id])),
                "right": recurse(int(tree_.children_right[node_id])),
            }
        value_counts = tree_.value[node_id][0]
        counts = {
            class_names[i]: round(float(value_counts[i]), 4)
            for i in range(len(class_names))
        }
        return {"counts": counts}

    return recurse(0)


def compute_metrics_dict(y_true, y_pred):
    confusion = {actual: {pred: 0 for pred in CLASSES} for actual in CLASSES}
    for actual, pred in zip(y_true, y_pred):
        confusion[actual][pred] += 1

    per_class = {}
    total_correct = 0
    total = len(y_true)
    f1_vals = []
    for cls in CLASSES:
        tp = confusion[cls][cls]
        row_sum = sum(confusion[cls].values())
        col_sum = sum(confusion[other][cls] for other in CLASSES)
        total_correct += tp
        prec = tp / col_sum if col_sum > 0 else 0.0
        rec = tp / row_sum if row_sum > 0 else 0.0
        f1 = (2 * prec * rec) / (prec + rec) if (prec + rec) > 0 else 0.0
        per_class[cls] = {
            "precision": round(prec * 100.0, 1),
            "recall": round(rec * 100.0, 1),
            "f1": round(f1 * 100.0, 1),
            "support": row_sum,
        }
        if row_sum > 0:
            f1_vals.append(f1)

    return {
        "accuracy": round((total_correct / total) * 100.0, 2) if total > 0 else None,
        "macro_f1": round((sum(f1_vals) / len(f1_vals)) * 100.0, 2) if f1_vals else None,
        "evaluated": total,
        "confusion": confusion,
        "per_class": per_class,
    }


def _pure_gini(rows):
    n = len(rows)
    if n == 0:
        return 0.0
    counts = Counter(r["label"] for r in rows)
    return 1.0 - sum((c / n) ** 2 for c in counts.values())


def _pure_leaf(rows):
    counts = {c: 0 for c in CLASSES}
    for r in rows:
        counts[r["label"]] += 1
    return {"counts": counts}


def _pure_build_tree(rows, feature_names, rng, depth, max_depth, max_features, gains):
    leaf = _pure_leaf(rows)
    n = len(rows)
    parent_gini = _pure_gini(rows)
    if depth >= max_depth or n < MIN_SAMPLES_SPLIT or parent_gini <= 0.0:
        return leaf

    cand_features = (
        rng.sample(feature_names, max_features)
        if max_features < len(feature_names)
        else list(feature_names)
    )
    best_score = parent_gini
    best_split = None
    for feat in cand_features:
        vals = sorted({float(r["features"].get(feat, 0.0)) for r in rows})
        if len(vals) < 2:
            continue
        for i in range(len(vals) - 1):
            thresh = (vals[i] + vals[i + 1]) / 2.0
            left = [r for r in rows if float(r["features"].get(feat, 0.0)) <= thresh]
            right = [r for r in rows if float(r["features"].get(feat, 0.0)) > thresh]
            if len(left) < MIN_SAMPLES_LEAF or len(right) < MIN_SAMPLES_LEAF:
                continue
            score = (len(left) * _pure_gini(left) + len(right) * _pure_gini(right)) / n
            if score < best_score:
                best_score = score
                best_split = (feat, thresh, left, right)

    if best_split is None:
        return leaf

    feat, thresh, left, right = best_split
    gains[feat] = gains.get(feat, 0.0) + max(0.0, (parent_gini - best_score) * n)
    return {
        "feature": feat,
        "threshold": round(float(thresh), 6),
        "left": _pure_build_tree(left, feature_names, rng, depth + 1, max_depth, max_features, gains),
        "right": _pure_build_tree(right, feature_names, rng, depth + 1, max_depth, max_features, gains),
    }


def classify_tree_detail(tree, features):
    node = tree
    while "feature" in node:
        val = float(features.get(node["feature"], 0.0))
        node = node["left"] if val <= float(node["threshold"]) else node["right"]
    counts = node["counts"]
    total = max(1e-9, sum(float(v) for v in counts.values()))
    best_label = max(counts.items(), key=lambda kv: kv[1])[0]
    expected_score = (
        float(counts.get("Low", 0.0)) * 0.0
        + float(counts.get("Medium", 0.0)) * 1.0
        + float(counts.get("High", 0.0)) * 2.0
    ) / total
    return {
        "label": best_label,
        "confidence": round((float(counts[best_label]) / total) * 100.0, 1),
        "expected_score": round(expected_score, 4),
        "counts": counts,
    }


def classify_tree(tree, features):
    return classify_tree_detail(tree, features)["label"]


def predict_forest(model, raw_features):
    normalized = normalize_feature_vector(raw_features)
    active_ctx = model.get("active_context_features") or []
    ctx_defaults = model.get("context_defaults") or {}
    for ctx_feat in active_ctx:
        if normalized.get(ctx_feat) is None:
            normalized[ctx_feat] = float(ctx_defaults.get(ctx_feat, 0.0))

    specialists_out = {}
    if model.get("specialists"):
        rf_input = {}
        use_expected = int(model.get("version") or 2) >= 3
        for domain_key, spec in SPECIALIST_DOMAINS.items():
            spec_model = model["specialists"][domain_key]
            detail = classify_tree_detail(spec_model["tree"], normalized)
            pred_level = detail["label"]
            rf_input[spec["meta_feature"]] = (
                float(detail["expected_score"]) if use_expected else float(LEVEL_TO_INT[pred_level])
            )
            specialists_out[domain_key] = {
                "label": spec["label"],
                "predicted_level": pred_level,
                "confidence": detail["confidence"],
                "expected_score": detail["expected_score"],
            }
        for ctx_feat in active_ctx:
            rf_input[ctx_feat] = float(normalized.get(ctx_feat, 0.0))
    else:
        rf_input = normalized

    votes = {c: 0 for c in CLASSES}
    for tree in model["trees"]:
        votes[classify_tree(tree, rf_input)] += 1
    total_trees = max(1, len(model["trees"]))
    vote_percentages = {c: round((votes[c] / total_trees) * 100.0, 1) for c in CLASSES}
    best_label = max(votes.items(), key=lambda kv: kv[1])[0]
    vote_share = round((votes[best_label] / total_trees) * 100.0, 2)
    return best_label, vote_share, specialists_out, vote_percentages


def build_detailed_evaluation_py(feat, predicted_level, vote_share, vote_percentages, specialists_out):
    ds = compute_domain_scores_py(feat)
    att_score = ds["attendance"]
    comp_score = ds["competition"]
    ach_score = ds["achievement"]
    belt_score = ds["belt"]
    domain_comp = ds["composite"]
    att_base = min(100.0, max(0.0, float(feat["attendance_rate"])))
    att_recent = min(100.0, max(0.0, float(feat["recent_30d_attendance_rate"])))
    max_abs = int(feat["max_consecutive_absences"])
    rf_expected = vote_percentages.get("High", 0.0) * 1.0 + vote_percentages.get("Medium", 0.0) * 0.5
    perf_score = round(min(100.0, max(0.0, domain_comp * 0.55 + rf_expected * 0.45)), 1)

    trend_diff = att_recent - att_base
    if predicted_level == "Low" or att_base < 45.0 or max_abs >= 6:
        risk_level = "High Risk"
    elif trend_diff <= -12.0 or max_abs >= 4 or (feat["grading_attempts"] > 0 and feat["grading_pass_rate"] < 60.0) or (predicted_level == "Medium" and att_base < 65.0):
        risk_level = "Moderate Risk"
    else:
        risk_level = "Low Risk"

    if att_base >= 75.0 and max_abs <= 3 and (feat["grading_attempts"] == 0 or feat["grading_pass_rate"] >= 75.0):
        grading_ready = "Ready for Grading"
    elif att_base >= 58.0:
        grading_ready = "Conditional"
    else:
        grading_ready = "Not Ready Yet"

    if att_base >= 75.0 and (feat["competition_wins"] > 0 or feat["current_belt_rank"] >= 4 or predicted_level == "High"):
        comp_ready = "Tournament Ready"
    elif att_base >= 60.0 and (feat["competition_count"] > 0 or feat["current_belt_rank"] >= 2):
        comp_ready = "Sparring Prep Needed"
    else:
        comp_ready = "Build Fundamentals First"

    scores_map = {
        "Attendance": att_score,
        "Belt Progression": belt_score,
        "Competition": comp_score,
        "Achievements": ach_score,
    }
    top_dom = max(scores_map.items(), key=lambda kv: kv[1])
    low_dom = min(scores_map.items(), key=lambda kv: kv[1])
    summary = (
        f"Rated {predicted_level} ({perf_score:.1f}/100) with {vote_share:.1f}% forest vote support "
        f"(H {vote_percentages.get('High', 0.0):.1f}% / M {vote_percentages.get('Medium', 0.0):.1f}% / L {vote_percentages.get('Low', 0.0):.1f}%). "
        f"Strongest pillar: {top_dom[0]} ({top_dom[1]:.1f}/100); biggest opportunity: {low_dom[0]} ({low_dom[1]:.1f}/100)."
    )
    return {
        "performance_score": perf_score,
        "attendance_score": att_score,
        "competition_score": comp_score,
        "achievement_score": ach_score,
        "belt_score": belt_score,
        "risk_level": risk_level,
        "grading_readiness": grading_ready,
        "competition_readiness": comp_ready,
        "analysis_summary": summary,
    }


def _stratified_folds(rows, n_folds):
    by_class = {}
    for idx, row in enumerate(rows):
        by_class.setdefault(row["label"], []).append(idx)
    folds = [0] * len(rows)
    for indices in by_class.values():
        for k, idx in enumerate(indices):
            folds[idx] = k % n_folds
    return folds


def _normalize_importance(gains):
    total = sum(gains.values())
    imp = {
        feat: round((val / total) * 100.0, 1) if total > 0 else 0.0
        for feat, val in gains.items()
    }
    return dict(sorted(imp.items(), key=lambda kv: kv[1], reverse=True))


def _prepare_rows_with_context(rows):
    prepared = [{"features": dict(r["features"]), "label": r["label"]} for r in rows]
    active_ctx, ctx_defaults = select_consistent_context_features(prepared)
    for row in prepared:
        for ctx_feat in active_ctx:
            if row["features"].get(ctx_feat) is None:
                row["features"][ctx_feat] = ctx_defaults[ctx_feat]
    domain_feature_map = {}
    for domain_key, spec in SPECIALIST_DOMAINS.items():
        feats = list(spec["features"])
        if domain_key == "attendance" and active_ctx:
            feats.extend(active_ctx)
        domain_feature_map[domain_key] = feats
    meta_features = [spec["meta_feature"] for spec in SPECIALIST_DOMAINS.values()] + list(active_ctx)
    return prepared, active_ctx, ctx_defaults, domain_feature_map, meta_features


def _sklearn_expected_scores(dt, X_val):
    probs = dt.predict_proba(X_val)
    weights = np.array([float(LEVEL_TO_INT[str(c)]) for c in dt.classes_], dtype=float)
    return np.round(probs @ weights, 4)


def train_with_sklearn(rows):
    prepared, active_ctx, ctx_defaults, domain_feature_map, meta_features = _prepare_rows_with_context(rows)
    n = len(prepared)
    y = np.array([r["label"] for r in prepared])
    class_counts = dict(Counter(y.tolist()))
    min_class_count = min(class_counts.values())
    n_folds = max(2, min(5, min_class_count))

    skf = StratifiedKFold(n_splits=n_folds, shuffle=True, random_state=42)
    oof_meta = np.zeros((n, len(meta_features)), dtype=float)
    specialist_oof_preds = {d: [None] * n for d in SPECIALIST_DOMAINS}

    for train_idx, val_idx in skf.split(np.zeros(n), y):
        for col_idx, (domain_key, _spec) in enumerate(SPECIALIST_DOMAINS.items()):
            d_feats = domain_feature_map[domain_key]
            X_d_train = np.array([[prepared[i]["features"][f] for f in d_feats] for i in train_idx], dtype=float)
            X_d_val = np.array([[prepared[i]["features"][f] for f in d_feats] for i in val_idx], dtype=float)
            dt = DecisionTreeClassifier(
                criterion="gini",
                max_depth=SPECIALIST_MAX_DEPTH,
                min_samples_split=MIN_SAMPLES_SPLIT,
                min_samples_leaf=MIN_SAMPLES_LEAF,
                random_state=42,
            )
            dt.fit(X_d_train, y[train_idx])
            scores = _sklearn_expected_scores(dt, X_d_val)
            preds = dt.predict(X_d_val)
            for local_pos, global_idx in enumerate(val_idx):
                oof_meta[global_idx, col_idx] = float(scores[local_pos])
                specialist_oof_preds[domain_key][global_idx] = str(preds[local_pos])

    for ctx_offset, ctx_feat in enumerate(active_ctx):
        col_idx = len(SPECIALIST_DOMAINS) + ctx_offset
        for i in range(n):
            oof_meta[i, col_idx] = float(prepared[i]["features"][ctx_feat])

    # Fit final 4 specialist Decision Trees on full data
    specialists = {}
    for domain_key, spec in SPECIALIST_DOMAINS.items():
        d_feats = domain_feature_map[domain_key]
        X_d_full = np.array([[r["features"][f] for f in d_feats] for r in prepared], dtype=float)
        dt_full = DecisionTreeClassifier(
            criterion="gini",
            max_depth=SPECIALIST_MAX_DEPTH,
            min_samples_split=MIN_SAMPLES_SPLIT,
            min_samples_leaf=MIN_SAMPLES_LEAF,
            random_state=42,
        )
        dt_full.fit(X_d_full, y)
        oof_m = compute_metrics_dict(y.tolist(), specialist_oof_preds[domain_key])
        d_imp = {
            d_feats[i]: round(float(dt_full.feature_importances_[i]) * 100.0, 1)
            for i in range(len(d_feats))
        }
        d_imp = dict(sorted(d_imp.items(), key=lambda kv: kv[1], reverse=True))
        specialists[domain_key] = {
            "label": spec["label"],
            "meta_feature": spec["meta_feature"],
            "features": d_feats,
            "max_depth": SPECIALIST_MAX_DEPTH,
            "oof_accuracy": oof_m["accuracy"],
            "oof_macro_f1": oof_m["macro_f1"],
            "feature_importance": d_imp,
            "tree": export_sklearn_tree(dt_full, d_feats, [str(c) for c in dt_full.classes_.tolist()]),
        }

    # Stage 2: 101-tree Random Forest on leak-free OOF specialist expected scores (+ active context)
    max_features_int = max(2, int(math.sqrt(len(meta_features))))
    clf = RandomForestClassifier(
        n_estimators=N_ESTIMATORS,
        max_depth=MAX_DEPTH,
        min_samples_split=MIN_SAMPLES_SPLIT,
        min_samples_leaf=MIN_SAMPLES_LEAF,
        max_features=max_features_int,
        oob_score=True,
        random_state=42,
        n_jobs=-1,
    )
    clf.fit(oof_meta, y)

    oob_probs = clf.oob_decision_function_
    valid_mask = ~np.isnan(oob_probs).any(axis=1)
    oob_y_true = y[valid_mask].tolist()
    oob_y_pred = [str(clf.classes_[idx]) for idx in np.argmax(oob_probs[valid_mask], axis=1)]
    oob_metrics = compute_metrics_dict(oob_y_true, oob_y_pred)

    # Full-pipeline Stratified K-Fold CV
    cv_scores = []
    if n_folds >= 2:
        for train_idx, test_idx in skf.split(np.zeros(n), y):
            fold_train = [prepared[i] for i in train_idx]
            fold_test = [prepared[i] for i in test_idx]
            fold_y_tr = y[train_idx]
            fold_y_te = y[test_idx]
            inner_min = min(Counter(fold_y_tr.tolist()).values())
            if inner_min < 2:
                continue
            inner_skf = StratifiedKFold(n_splits=min(5, inner_min), shuffle=True, random_state=42)
            inner_oof = np.zeros((len(fold_train), len(meta_features)), dtype=float)
            test_meta = np.zeros((len(fold_test), len(meta_features)), dtype=float)
            for col_idx, (domain_key, _spec) in enumerate(SPECIALIST_DOMAINS.items()):
                d_feats = domain_feature_map[domain_key]
                X_tr_d = np.array([[r["features"][f] for f in d_feats] for r in fold_train], dtype=float)
                X_te_d = np.array([[r["features"][f] for f in d_feats] for r in fold_test], dtype=float)
                for in_tr, in_va in inner_skf.split(X_tr_d, fold_y_tr):
                    dt_in = DecisionTreeClassifier(
                        criterion="gini",
                        max_depth=SPECIALIST_MAX_DEPTH,
                        min_samples_split=MIN_SAMPLES_SPLIT,
                        min_samples_leaf=MIN_SAMPLES_LEAF,
                        random_state=42,
                    )
                    dt_in.fit(X_tr_d[in_tr], fold_y_tr[in_tr])
                    sc = _sklearn_expected_scores(dt_in, X_tr_d[in_va])
                    for lp, gi in enumerate(in_va):
                        inner_oof[gi, col_idx] = float(sc[lp])
                dt_f = DecisionTreeClassifier(
                    criterion="gini",
                    max_depth=SPECIALIST_MAX_DEPTH,
                    min_samples_split=MIN_SAMPLES_SPLIT,
                    min_samples_leaf=MIN_SAMPLES_LEAF,
                    random_state=42,
                )
                dt_f.fit(X_tr_d, fold_y_tr)
                test_meta[:, col_idx] = _sklearn_expected_scores(dt_f, X_te_d)
            for ctx_offset, ctx_feat in enumerate(active_ctx):
                col_idx = len(SPECIALIST_DOMAINS) + ctx_offset
                inner_oof[:, col_idx] = [float(r["features"][ctx_feat]) for r in fold_train]
                test_meta[:, col_idx] = [float(r["features"][ctx_feat]) for r in fold_test]
            rf_cv = RandomForestClassifier(
                n_estimators=N_ESTIMATORS,
                max_depth=MAX_DEPTH,
                min_samples_split=MIN_SAMPLES_SPLIT,
                min_samples_leaf=MIN_SAMPLES_LEAF,
                max_features=max_features_int,
                random_state=42,
            )
            rf_cv.fit(inner_oof, fold_y_tr)
            cv_scores.append(float(accuracy_score(fold_y_te, rf_cv.predict(test_meta))))
    cv_accuracy = round((sum(cv_scores) / len(cv_scores)) * 100.0, 2) if cv_scores else None

    # 80/20 Stratified Holdout Test Accuracy
    test_accuracy = None
    if n >= 20 and min_class_count >= 3:
        idx_all = np.arange(n)
        tr_idx, te_idx = train_test_split(idx_all, test_size=0.2, stratify=y, random_state=42)
        tr_rows = [prepared[i] for i in tr_idx]
        te_rows = [prepared[i] for i in te_idx]
        y_tr, y_te = y[tr_idx], y[te_idx]
        inner_min = min(Counter(y_tr.tolist()).values())
        if inner_min >= 2:
            inner_skf = StratifiedKFold(n_splits=min(5, inner_min), shuffle=True, random_state=42)
            tr_meta = np.zeros((len(tr_rows), len(meta_features)), dtype=float)
            te_meta = np.zeros((len(te_rows), len(meta_features)), dtype=float)
            for col_idx, (domain_key, _spec) in enumerate(SPECIALIST_DOMAINS.items()):
                d_feats = domain_feature_map[domain_key]
                X_tr_d = np.array([[r["features"][f] for f in d_feats] for r in tr_rows], dtype=float)
                X_te_d = np.array([[r["features"][f] for f in d_feats] for r in te_rows], dtype=float)
                for in_tr, in_va in inner_skf.split(X_tr_d, y_tr):
                    dt_in = DecisionTreeClassifier(
                        criterion="gini",
                        max_depth=SPECIALIST_MAX_DEPTH,
                        min_samples_split=MIN_SAMPLES_SPLIT,
                        min_samples_leaf=MIN_SAMPLES_LEAF,
                        random_state=42,
                    )
                    dt_in.fit(X_tr_d[in_tr], y_tr[in_tr])
                    sc = _sklearn_expected_scores(dt_in, X_tr_d[in_va])
                    for lp, gi in enumerate(in_va):
                        tr_meta[gi, col_idx] = float(sc[lp])
                dt_f = DecisionTreeClassifier(
                    criterion="gini",
                    max_depth=SPECIALIST_MAX_DEPTH,
                    min_samples_split=MIN_SAMPLES_SPLIT,
                    min_samples_leaf=MIN_SAMPLES_LEAF,
                    random_state=42,
                )
                dt_f.fit(X_tr_d, y_tr)
                te_meta[:, col_idx] = _sklearn_expected_scores(dt_f, X_te_d)
            for ctx_offset, ctx_feat in enumerate(active_ctx):
                col_idx = len(SPECIALIST_DOMAINS) + ctx_offset
                tr_meta[:, col_idx] = [float(r["features"][ctx_feat]) for r in tr_rows]
                te_meta[:, col_idx] = [float(r["features"][ctx_feat]) for r in te_rows]
            holdout_clf = RandomForestClassifier(
                n_estimators=N_ESTIMATORS,
                max_depth=MAX_DEPTH,
                min_samples_split=MIN_SAMPLES_SPLIT,
                min_samples_leaf=MIN_SAMPLES_LEAF,
                max_features=max_features_int,
                random_state=42,
            )
            holdout_clf.fit(tr_meta, y_tr)
            test_accuracy = round(float(accuracy_score(y_te, holdout_clf.predict(te_meta))) * 100.0, 2)

    feature_importance = {
        meta_features[i]: round(float(clf.feature_importances_[i]) * 100.0, 1)
        for i in range(len(meta_features))
    }
    feature_importance = dict(sorted(feature_importance.items(), key=lambda kv: kv[1], reverse=True))

    class_names = [str(c) for c in clf.classes_.tolist()]
    exported_trees = [export_sklearn_tree(est, meta_features, class_names) for est in clf.estimators_]

    return {
        "version": MODEL_VERSION,
        "architecture": "taekwondo-stacked-4dt-random-forest",
        "engine": "python-sklearn-taekwondo-stacked-rf",
        "n_estimators": N_ESTIMATORS,
        "max_depth": MAX_DEPTH,
        "specialist_max_depth": SPECIALIST_MAX_DEPTH,
        "max_features": max_features_int,
        "features": FEATURES,
        "meta_features": meta_features,
        "active_context_features": active_ctx,
        "context_defaults": ctx_defaults,
        "classes": CLASSES,
        "specialists": specialists,
        "trees": exported_trees,
        "training_samples": n,
        "class_counts": {c: int(class_counts.get(c, 0)) for c in CLASSES},
        "oob_accuracy": oob_metrics["accuracy"],
        "oob_evaluated": oob_metrics["evaluated"],
        "cv_accuracy": cv_accuracy,
        "test_accuracy": test_accuracy,
        "macro_f1": oob_metrics["macro_f1"],
        "per_class": oob_metrics["per_class"],
        "confusion": oob_metrics["confusion"],
        "feature_importance": feature_importance,
        "trained_at": datetime.now(timezone.utc).isoformat(),
    }


def train_pure_python(rows):
    prepared, active_ctx, ctx_defaults, domain_feature_map, meta_features = _prepare_rows_with_context(rows)
    rng = random.Random(42)
    n = len(prepared)
    class_counts = Counter(r["label"] for r in prepared)
    n_folds = max(2, min(5, min(class_counts.values())))
    fold_ids = _stratified_folds(prepared, n_folds)

    meta_rows = [
        {
            "features": {ctx: float(r["features"][ctx]) for ctx in active_ctx},
            "label": r["label"],
        }
        for r in prepared
    ]
    specialist_oof_preds = {d: [None] * n for d in SPECIALIST_DOMAINS}

    for fold in range(n_folds):
        fold_train = [prepared[i] for i in range(n) if fold_ids[i] != fold]
        fold_val_indices = [i for i in range(n) if fold_ids[i] == fold]
        for domain_key, spec in SPECIALIST_DOMAINS.items():
            d_feats = domain_feature_map[domain_key]
            dummy_gains = {f: 0.0 for f in d_feats}
            dt = _pure_build_tree(
                fold_train, d_feats, rng, 0, SPECIALIST_MAX_DEPTH, len(d_feats), dummy_gains
            )
            for idx in fold_val_indices:
                detail = classify_tree_detail(dt, prepared[idx]["features"])
                meta_rows[idx]["features"][spec["meta_feature"]] = float(detail["expected_score"])
                specialist_oof_preds[domain_key][idx] = detail["label"]

    y_all = [r["label"] for r in prepared]
    specialists = {}
    for domain_key, spec in SPECIALIST_DOMAINS.items():
        d_feats = domain_feature_map[domain_key]
        d_gains = {f: 0.0 for f in d_feats}
        full_tree = _pure_build_tree(
            prepared, d_feats, rng, 0, SPECIALIST_MAX_DEPTH, len(d_feats), d_gains
        )
        oof_m = compute_metrics_dict(y_all, specialist_oof_preds[domain_key])
        specialists[domain_key] = {
            "label": spec["label"],
            "meta_feature": spec["meta_feature"],
            "features": d_feats,
            "max_depth": SPECIALIST_MAX_DEPTH,
            "oof_accuracy": oof_m["accuracy"],
            "oof_macro_f1": oof_m["macro_f1"],
            "feature_importance": _normalize_importance(d_gains),
            "tree": full_tree,
        }

    max_features_int = max(2, int(math.sqrt(len(meta_features))))
    gains = {f: 0.0 for f in meta_features}
    oob_votes = [{c: 0 for c in CLASSES} for _ in range(n)]
    trees = []

    for _ in range(N_ESTIMATORS):
        indices = [rng.randrange(n) for _ in range(n)]
        in_bag = set(indices)
        bootstrap = [meta_rows[i] for i in indices]
        tree = _pure_build_tree(
            bootstrap, meta_features, rng, 0, MAX_DEPTH, max_features_int, gains
        )
        trees.append(tree)
        for idx in range(n):
            if idx not in in_bag:
                pred = classify_tree(tree, meta_rows[idx]["features"])
                oob_votes[idx][pred] += 1

    y_true, y_pred = [], []
    for idx in range(n):
        if sum(oob_votes[idx].values()) == 0:
            continue
        y_true.append(meta_rows[idx]["label"])
        y_pred.append(max(oob_votes[idx].items(), key=lambda kv: kv[1])[0])

    oob_metrics = compute_metrics_dict(y_true, y_pred)

    return {
        "version": MODEL_VERSION,
        "architecture": "taekwondo-stacked-4dt-random-forest",
        "engine": "python-pure-taekwondo-stacked-rf",
        "n_estimators": N_ESTIMATORS,
        "max_depth": MAX_DEPTH,
        "specialist_max_depth": SPECIALIST_MAX_DEPTH,
        "max_features": max_features_int,
        "features": FEATURES,
        "meta_features": meta_features,
        "active_context_features": active_ctx,
        "context_defaults": ctx_defaults,
        "classes": CLASSES,
        "specialists": specialists,
        "trees": trees,
        "training_samples": n,
        "class_counts": {c: int(class_counts.get(c, 0)) for c in CLASSES},
        "oob_accuracy": oob_metrics["accuracy"],
        "oob_evaluated": oob_metrics["evaluated"],
        "cv_accuracy": None,
        "test_accuracy": None,
        "macro_f1": oob_metrics["macro_f1"],
        "per_class": oob_metrics["per_class"],
        "confusion": oob_metrics["confusion"],
        "feature_importance": _normalize_importance(gains),
        "trained_at": datetime.now(timezone.utc).isoformat(),
    }


def main():
    parser = argparse.ArgumentParser(
        description="Train and evaluate the Taekwondo Stacked 4-Decision-Tree + Random Forest classifier."
    )
    parser.add_argument(
        "--apply",
        action="store_true",
        help="Write generated predictions for all active students into MySQL model_predictions.",
    )
    parser.add_argument(
        "--bootstrap-rubric",
        action="store_true",
        help="If fewer than 30 coach assessments exist, insert starter assessments using the Taekwondo rubric.",
    )
    parser.add_argument(
        "--refresh-rubric",
        action="store_true",
        help="Recalculate and upsert rubric starter assessments for all active students (e.g. after importing new competition records).",
    )
    parser.add_argument(
        "--period-days",
        type=int,
        default=365,
        help="Observation period length in days (default: 365 Annual Season; use 0 for full student enrollment history).",
    )
    parser.add_argument(
        "--output",
        type=Path,
        default=MODEL_OUTPUT_PATH,
        help="Path to save the portable JSON Stacked Random Forest model.",
    )
    args = parser.parse_args()

    conn = connect_to_database()
    try:
        rows = fetch_assessments_from_db(conn)
        if args.refresh_rubric or (args.bootstrap_rubric and len(rows) < MIN_TRAINING_SAMPLES):
            students = fetch_active_student_features_from_db(conn, period_days=args.period_days)
            today_str = datetime.now().strftime("%Y-%m-%d")
            cursor = conn.cursor()
            inserted = 0
            for stu in students:
                feat = stu["features"]
                lvl = suggest_rubric_level(feat)
                upsert_clause = (
                    """
                    ON DUPLICATE KEY UPDATE
                        period_length = VALUES(period_length),
                        training_type = VALUES(training_type),
                        attended_sessions = VALUES(attended_sessions),
                        eligible_sessions = VALUES(eligible_sessions),
                        attendance_rate = VALUES(attendance_rate),
                        recent_30d_attendance_rate = VALUES(recent_30d_attendance_rate),
                        max_consecutive_absences = VALUES(max_consecutive_absences),
                        competition_count = VALUES(competition_count),
                        competition_wins = VALUES(competition_wins),
                        competition_losses = VALUES(competition_losses),
                        competition_win_rate = VALUES(competition_win_rate),
                        competition_outcome = VALUES(competition_outcome),
                        competition_result_score = VALUES(competition_result_score),
                        achievement_count = VALUES(achievement_count),
                        achievement_type_code = VALUES(achievement_type_code),
                        gold_count = VALUES(gold_count),
                        silver_count = VALUES(silver_count),
                        bronze_count = VALUES(bronze_count),
                        general_achievement_count = VALUES(general_achievement_count),
                        current_belt = VALUES(current_belt),
                        previous_belt = VALUES(previous_belt),
                        current_belt_rank = VALUES(current_belt_rank),
                        previous_belt_rank = VALUES(previous_belt_rank),
                        belt_change = VALUES(belt_change),
                        belt_progression = VALUES(belt_progression),
                        grading_attempts = VALUES(grading_attempts),
                        grading_pass_rate = VALUES(grading_pass_rate),
                        actual_level = VALUES(actual_level)
                    """
                    if args.refresh_rubric
                    else ""
                )
                insert_verb = "INSERT INTO" if args.refresh_rubric else "INSERT IGNORE INTO"
                cursor.execute(
                    f"""
                    {insert_verb} performance_assessments
                        (student_id, assessed_on, period_length, training_type,
                         attended_sessions, eligible_sessions, attendance_rate,
                         recent_30d_attendance_rate, max_consecutive_absences,
                         competition_count, competition_wins, competition_losses,
                         competition_win_rate, competition_outcome, competition_result_score,
                         achievement_count, achievement_type_code, gold_count, silver_count,
                         bronze_count, general_achievement_count,
                         current_belt, previous_belt, current_belt_rank, previous_belt_rank,
                         belt_change, belt_progression, grading_attempts, grading_pass_rate,
                         actual_level)
                    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
                    {upsert_clause}
                    """,
                    (
                        stu["id"],
                        today_str,
                        stu["period_length"],
                        stu["training_type"],
                        int(feat["attended_sessions"]),
                        int(feat["eligible_sessions"]),
                        feat["attendance_rate"],
                        feat["recent_30d_attendance_rate"],
                        int(feat["max_consecutive_absences"]),
                        int(feat["competition_count"]),
                        int(feat["competition_wins"]),
                        int(feat["competition_losses"]),
                        feat["competition_win_rate"],
                        int(feat["competition_outcome"]),
                        int(feat["competition_result_score"]),
                        int(feat["achievement_count"]),
                        int(feat["achievement_type_code"]),
                        int(feat["gold_count"]),
                        int(feat["silver_count"]),
                        int(feat["bronze_count"]),
                        int(feat["general_achievement_count"]),
                        stu["current_belt"],
                        stu["previous_belt"],
                        int(feat["current_belt_rank"]),
                        int(feat["previous_belt_rank"]),
                        int(feat["belt_change"]),
                        int(feat["belt_progression"]),
                        int(feat["grading_attempts"]),
                        feat["grading_pass_rate"],
                        lvl,
                    ),
                )
                if cursor.rowcount > 0:
                    inserted += 1
            conn.commit()
            cursor.close()
            print(f"Bootstrapped {inserted} Taekwondo rubric starter assessments.")
            rows = fetch_assessments_from_db(conn)

        counts = Counter(r["label"] for r in rows)
        if len(rows) < MIN_TRAINING_SAMPLES or any(counts[c] < MIN_SAMPLES_PER_LEVEL for c in CLASSES):
            print(
                f"Insufficient labeled data: {len(rows)} assessments "
                f"(Low={counts['Low']}, Medium={counts['Medium']}, High={counts['High']}).\n"
                f"Need at least {MIN_TRAINING_SAMPLES} assessments and {MIN_SAMPLES_PER_LEVEL} per level.\n"
                "Record assessments on the Performance Prediction page or re-run with --bootstrap-rubric.",
                file=sys.stderr,
            )
            return 1

        engine_label = "scikit-learn Taekwondo 4-DT + RandomForest" if HAS_SKLEARN else "pure-Python Taekwondo 4-DT + RandomForest"
        print(f"Training {engine_label} ({N_ESTIMATORS} trees) on {len(rows)} assessments...")
        model = train_with_sklearn(rows) if HAS_SKLEARN else train_pure_python(rows)

        args.output.parent.mkdir(parents=True, exist_ok=True)
        args.output.write_text(json.dumps(model, indent=2), encoding="utf-8")

        print(f"Model saved to: {args.output}")
        print("Stage 1 — Specialist Decision Trees (Stratified OOF Accuracy):")
        for _d_key, spec_m in model["specialists"].items():
            print(f"  - {spec_m['label']:32s}: OOF Acc = {spec_m['oof_accuracy']}% | Macro F1 = {spec_m['oof_macro_f1']}%")
        print(f"Active Context Features : {', '.join(model['active_context_features']) or 'None (not consistently varying)'}")
        print(f"Stage 2 — 101-Tree Random Forest OOB Accuracy : {model['oob_accuracy']}% ({model['oob_evaluated']} samples)")
        if model.get("cv_accuracy") is not None:
            print(f"Full-Pipeline 5-Fold CV Accuracy              : {model['cv_accuracy']}%")
        if model.get("test_accuracy") is not None:
            print(f"Full-Pipeline 80/20 Holdout Test Accuracy     : {model['test_accuracy']}%")
        print(f"Macro F1-Score                                : {model['macro_f1']}%")
        print("Random Forest Domain Importance:")
        for feat, pct in model["feature_importance"].items():
            print(f"  - {feat:26s}: {pct:5.1f}%")

        if args.apply:
            students = fetch_active_student_features_from_db(conn, period_days=args.period_days)
            cursor = conn.cursor()
            pred_counts = Counter()
            for stu in students:
                feat = stu["features"]
                level, vote_share, specs, vote_pcts = predict_forest(model, feat)
                det = build_detailed_evaluation_py(feat, level, vote_share, vote_pcts, specs)
                pred_counts[level] += 1
                cursor.execute(
                    """
                    INSERT INTO model_predictions
                        (student_id, period_length, training_type,
                         attended_sessions, eligible_sessions, attendance_rate,
                         recent_30d_attendance_rate, max_consecutive_absences,
                         competition_count, competition_wins, competition_losses,
                         competition_win_rate, competition_outcome, competition_result_score,
                         achievement_count, achievement_type_code, gold_count, silver_count,
                         bronze_count, general_achievement_count,
                         current_belt, previous_belt, current_belt_rank, previous_belt_rank,
                         belt_change, belt_progression, grading_attempts, grading_pass_rate,
                         attendance_dt_level, competition_dt_level, achievement_dt_level, belt_dt_level,
                         predicted_level, vote_share,
                         vote_high_pct, vote_medium_pct, vote_low_pct,
                         performance_score, attendance_score, competition_score, achievement_score, belt_score,
                         risk_level, grading_readiness, competition_readiness, analysis_summary,
                         training_sample_count)
                    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
                    """,
                    (
                        stu["id"],
                        stu["period_length"],
                        stu["training_type"],
                        int(feat["attended_sessions"]),
                        int(feat["eligible_sessions"]),
                        feat["attendance_rate"],
                        feat["recent_30d_attendance_rate"],
                        int(feat["max_consecutive_absences"]),
                        int(feat["competition_count"]),
                        int(feat["competition_wins"]),
                        int(feat["competition_losses"]),
                        feat["competition_win_rate"],
                        int(feat["competition_outcome"]),
                        int(feat["competition_result_score"]),
                        int(feat["achievement_count"]),
                        int(feat["achievement_type_code"]),
                        int(feat["gold_count"]),
                        int(feat["silver_count"]),
                        int(feat["bronze_count"]),
                        int(feat["general_achievement_count"]),
                        stu["current_belt"],
                        stu["previous_belt"],
                        int(feat["current_belt_rank"]),
                        int(feat["previous_belt_rank"]),
                        int(feat["belt_change"]),
                        int(feat["belt_progression"]),
                        int(feat["grading_attempts"]),
                        feat["grading_pass_rate"],
                        specs["attendance"]["predicted_level"],
                        specs["competition"]["predicted_level"],
                        specs["achievement"]["predicted_level"],
                        specs["belt"]["predicted_level"],
                        level,
                        vote_share,
                        vote_pcts["High"],
                        vote_pcts["Medium"],
                        vote_pcts["Low"],
                        det["performance_score"],
                        det["attendance_score"],
                        det["competition_score"],
                        det["achievement_score"],
                        det["belt_score"],
                        det["risk_level"],
                        det["grading_readiness"],
                        det["competition_readiness"],
                        det["analysis_summary"],
                        len(rows),
                    ),
                )
            conn.commit()
            cursor.close()
            print(
                f"Saved stacked predictions for {len(students)} active students: "
                f"High={pred_counts['High']}, Medium={pred_counts['Medium']}, Low={pred_counts['Low']}."
            )
        return 0
    finally:
        conn.close()


if __name__ == "__main__":
    sys.exit(main())
