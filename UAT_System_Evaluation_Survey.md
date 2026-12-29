# User Acceptance Testing (UAT) & System Evaluation Survey
**Project Title:** Performance Prediction-Based Taekwondo Student Management System  
**Student:** Wong Jun Jie (`QIU-202407-007477`)  
**Programme:** Bachelor of Computer Science (Hons), Quest International University (`BCS3204 Project 2`)  
**Supervisor:** Mr Jivindra Kalaichelven  

---

## Google Forms Setup Settings (Check Before Sharing)
1. **Form Title:** `User Acceptance & Usability Survey: Performance Prediction-Based Taekwondo Student Management System`
2. **Settings → Responses → Collect email addresses:** Set to **Do not collect** *(required for anonymity under PDPA 2010 and QIU FYP Handbook Section 4.5)*.
3. **Settings → Responses → Limit to 1 response:** Leave **Off** if you want fully anonymous responses without requiring Google sign-in, or **On** only if respondents agree to sign in (still with email collection turned off).
4. **Question Types:**
   - Section A consent: **Checkboxes** (Required)
   - Section B profile: **Multiple choice** (Required)
   - Sections C–E Likert items: **Linear scale (1 to 5)** — Label `1 = Strongly Disagree`, `5 = Strongly Agree` (Required) — or a **Multiple-choice grid** per section for a compact layout.
   - Section F open-ended items: **Paragraph** (Optional)

---

## Pre-Survey Hands-On UAT Walkthrough (Give to Participants First, ~5–10 mins)
Ask each participant to test the following 5 tasks on the live system before submitting the form:
1. **Task 1 (Login & Dashboard):** Sign in to the system and review the main dashboard summary metrics.
2. **Task 2 (Student Management & QR Card):** Register or inspect a sample student record and view/preview the student's QR ID card.
3. **Task 3 (QR Attendance & Analytics):** Record attendance using the QR Code Attendance module (and test duplicate/invalid handling) and check the attendance overview.
4. **Task 4 (Activity Records):** Add or review a sample Competition, Achievement, or Belt Grading entry.
5. **Task 5 (AI Performance Prediction & Reports):** Open the Performance Prediction module to view a student's predicted performance class (*Low / Medium / High*) and recommendation, then generate/export a report.

---

## Section A: Participant Information & Informed Consent

**Description text (paste into Google Forms Form Description / Section A):**
> You are invited to participate in a short User Acceptance Testing (UAT) and Usability Survey for the **Performance Prediction-Based Taekwondo Student Management System**, developed as a Final Year Project (BCS3204 Project 2) at the School of Computing, Faculty of Computing and Engineering, Quest International University (QIU).
>
> **Purpose:** To evaluate the usability, functionality, and usefulness of the system—including QR code attendance tracking, club record management, attendance analytics, and Random Forest-based performance prediction—for Taekwondo coaches and administrators.
>
> **Voluntary Participation & Privacy (PDPA 2010):** Participation is completely voluntary and takes approximately 3–5 minutes. **No personal identifying information** (such as your name, IC number, phone number, or email address) is collected. All responses are anonymous and will be used solely in aggregated form for academic reporting and system improvement.

**Q1. Informed Consent** *(Checkboxes — Required)*  
- [ ] I have read and understood the information above, I am 18 years old or above (or participating with authorised academy permission), and I voluntarily consent to take part in this survey.

---

## Section B: Respondent Background (Non-Identifying)

**Q2. What is your role?** *(Multiple choice — Required)*
- Taekwondo Head Coach / Master
- Assistant Coach / Instructor
- Club / Academy Administrator
- Senior Student / Technical Evaluator (testing in a coach/admin role)
- Other: `________`

**Q3. How many years of experience do you have in Taekwondo coaching, club administration, or sports/IT management?** *(Multiple choice — Required)*
- Less than 1 year
- 1 – 3 years
- 4 – 6 years
- More than 6 years

**Q4. How are student records and attendance currently managed in your club/experience?** *(Checkboxes — Required)*
- Paper attendance sheets / physical logbooks
- Spreadsheets (e.g., Microsoft Excel / Google Sheets)
- General messaging or form tools (e.g., WhatsApp / Google Forms)
- Dedicated sports or student management software
- Not applicable / Evaluator only

---

## Section C: System Usability & User Interface (UI/UX)
*Rate each statement from **1 (Strongly Disagree)** to **5 (Strongly Agree)**.*

| No. | Statement | Scale |
| :--- | :--- | :--- |
| **Q5** | The system interface (login, sidebar navigation, and dashboard) is clean, consistent, and easy to understand. | 1 – 5 |
| **Q6** | It is easy to learn how to navigate and operate the system without needing technical training. | 1 – 5 |
| **Q7** | Forms, buttons, tables, and status messages (success/error feedback) are clear and responsive. | 1 – 5 |
| **Q8** | The system responds quickly when loading records, scanning QR codes, and generating outputs. | 1 – 5 |

---

## Section D: Core Management & QR Attendance Functionality
*Rate each statement from **1 (Strongly Disagree)** to **5 (Strongly Agree)**.*

| No. | Statement | Scale |
| :--- | :--- | :--- |
| **Q9** | The Student Management module effectively centralises student profiles, belt levels, and QR ID cards. | 1 – 5 |
| **Q10** | QR code verification makes recording attendance faster and less error-prone than manual paper or spreadsheet tracking. | 1 – 5 |
| **Q11** | The system handles invalid or duplicate attendance entries appropriately with clear feedback. | 1 – 5 |
| **Q12** | The Competition, Achievement, and Belt Grading modules accurately capture Taekwondo-specific student progression records. | 1 – 5 |
| **Q13** | The Attendance Analytics and Report Export (PDF / Excel) features save administrative time and produce useful summaries. | 1 – 5 |

---

## Section E: AI Performance Prediction & Overall Acceptance
*Rate each statement from **1 (Strongly Disagree)** to **5 (Strongly Agree)**.*

| No. | Statement | Scale |
| :--- | :--- | :--- |
| **Q14** | The Performance Prediction results (*Low / Medium / High*) and coaching recommendations are presented clearly and are easy to interpret. | 1 – 5 |
| **Q15** | The prediction module provides helpful data-driven decision support for identifying students who need extra training or are ready for competitions/grading (as a supplement to coach judgement). | 1 – 5 |
| **Q16** | I trust that the system appropriately protects student privacy (e.g., authorised login and avoiding unnecessary sensitive data on QR cards). | 1 – 5 |
| **Q17** | Overall, I am satisfied with the Performance Prediction-Based Taekwondo Student Management System. | 1 – 5 |
| **Q18** | I would recommend or be willing to adopt this system for managing a Taekwondo academy or training centre. | 1 – 5 |

---

## Section F: Open-Ended Feedback

**Q19.** Which feature(s) of the system did you find most useful? *(Paragraph — Optional)*

**Q20.** Did you encounter any bugs, errors, or confusing parts while using the system? If yes, please describe them. *(Paragraph — Optional)*

**Q21.** What improvements or additional features would you suggest for future versions of the system? *(Paragraph — Optional)*

---

## Quick Guide for Reporting Results in Chapter 5
After collecting responses and exporting them to Excel/CSV:
1. **Report Respondent Count:** State total respondents ($N$) and role breakdown (Section B) in a small summary table (`Table 5.x`).
2. **Calculate Item Scores (Sections C–E):**
   - **Mean Score** per question (out of 5.00) and **Overall Category Mean** (Usability, Core Functionality, AI Prediction & Acceptance).
   - **Positive Agreement (%)** = percentage of respondents answering **4 (Agree)** or **5 (Strongly Agree)**.
   - Suggested interpretation scale: `4.21–5.00 = Very High / Strongly Accepted`, `3.41–4.20 = High / Accepted`, `2.61–3.40 = Moderate`, `1.81–2.60 = Low`, `1.00–1.80 = Very Low`.
3. **Visualise:** Create one clean horizontal bar chart (`Figure 5.x`) comparing the mean scores across the three categories or all 14 Likert items.
4. **Analyse Open-Ended Responses (Section F):** Group comments into 2–4 themes (matching your Section 3.1.7 thematic analysis): e.g., *Strengths*, *Usability Issues Fixed*, and *Suggested Future Enhancements* (link these to Chapter 6 Section 6.3).
5. **Attach Evidence in Appendix:** Include a blank printout/PDF of this Google Form + anonymised summary charts (no respondent emails or personal details) in your thesis Appendix.
