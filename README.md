<div align="center">

<br/>

# Motta Polytechnic College
### **Academic & Student Management Portal**

![PHP](https://img.shields.io/badge/PHP-8.x-777BB4?style=for-the-badge&logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/Database-MySQL%20%2F%20MariaDB-4479A1?style=for-the-badge&logo=mysql&logoColor=white)
![HTML5](https://img.shields.io/badge/Frontend-HTML5%20%7C%20CSS3%20%7C%20JS-E34F26?style=for-the-badge&logo=html5&logoColor=white)
![Status](https://img.shields.io/badge/Status-Active%20Portal-059669?style=for-the-badge)

**Official web-based academic management system for Motta Polytechnic College (Motta, Amhara Region, Ethiopia).**

[Explore Portal](#-key-features) | [User Roles](#-role-based-portals) | [Setup Guide](#-local--server-setup) | [Contact](#-contact--support)

</div>

---

## Overview

The **Motta Polytechnic College Academic & Student Management Portal** unifies student registration, course enrollment, flexible lecturer grading, department head oversight, registrar records, and administrative controls into a single role-based web platform.

<table>
  <tr>
    <td bgcolor="#ecfdf5"><strong>Location</strong><br/>Motta Town, Amhara Region, Ethiopia</td>
    <td bgcolor="#eff6ff"><strong>Institution</strong><br/>Motta Polytechnic College</td>
    <td bgcolor="#f5f3ff"><strong>Architecture</strong><br/>PHP + MySQL + Role Dashboards</td>
    <td bgcolor="#fffbeb"><strong>Security</strong><br/>Session Auth + Server Validation</td>
  </tr>
</table>

---

## Key Features

- **Colorful Landing & Onboarding (`index.php`):** Includes **About Us** (location, current stage, establishment/students, multi-department faculty), **Steps Account** guide, **Contact Us**, and quick navigation buttons.
- **Student Registration (`register.php`):** Features full student details, **Confirm Password** matching check (client & server side), profile photo upload, automatic Student ID generation, and instant redirect to `login.php` with a success banner.
- **Role-Based Sign In (`login.php`):** Verifies credentials securely and routes users directly to their respective dashboard.
- **Flexible Lecturer Assessment (`lecturer/grades.php`):** Supports dynamic assessment components with custom names and weights totaling up to 100 max points, enforced via server-side validation and lock rules.
- **Result Review & History (`head/student_result.php`, `lecturer/result_history.php`):** Enables structured review, breakdown tracking, and record history across workflows.

---

## Role-Based Portals

| Role | Dashboard Entry | Core Responsibilities |
| :--- | :--- | :--- |
| **Student** | `student/dashboard.php` | Registration, courses, timetable, attendance, results, receipts, profile |
| **Lecturer** | `lecturer/dashboard.php` | Assigned courses, attendance, dynamic grade entry, result history |
| **Department Head** | `head/dashboard.php` | Department courses, lecturers, students, and student result review |
| **Registrar** | `registrar/dashboard.php` | Admissions, applications, approvals, academic records, student results |
| **Admin** | `admin/dashboard.php` | System-wide management, accounts, and portal configuration |

---

## Project Structure

```text
motta_poly/
|-- index.php                  # Landing page (About Us, Steps Account, Contact Us)
|-- login.php                  # Role-based authentication & flash banner
|-- register.php               # Student registration with Confirm Password & redirect
|-- profile.php                # User profile management
|-- db.php / database.php      # Database connection configuration
|-- css/style.css              # Shared portal styles
|-- images/motta_logo.jpg      # College emblem
|-- student/                   # Student portal pages
|-- lecturer/                  # Lecturer portal pages
|-- head/                      # Department head portal pages
|-- registrar/                 # Registrar portal pages
|-- admin/                     # Admin portal pages
`-- dashboards/                # Shared dashboard views & helpers
```

---

## Local & Server Setup

1. **Clone the repository:**
   ```bash
   git clone [https://github.com/chacha-it-deve-2018/MOTTA_POLYTECHNIC_COLLEG.git](https://github.com/chacha-it-deve-2018/MOTTA_POLYTECHNIC_COLLEG.git)
   cd MOTTA_POLYTECHNIC_COLLEG
   ```
2. **Configure Database:** Import your MySQL schema and configure credentials in `db.php` (keep local secrets out of version control via `.gitignore`).
3. **Run on PHP / Apache:** Serve the project directory through Apache/Nginx/PHP and open `index.php` in your browser.

---

## Contact & Support

- **Phone:** `0919961315`
- **Email:** `chalachewbelay43@gmail.com`
- **Developer:** Chalachew Belay (`chacha-it-deve-2018`)

<div align="center">
  <br/>
  <strong>Motta Polytechnic College - Building Practical & Digital Excellence</strong>
</div>
