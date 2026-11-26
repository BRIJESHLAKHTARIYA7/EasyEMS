# EasyEMS - Employee Management System

Full-stack HR & Employee Management System built with **Vanilla HTML5, CSS3, and JavaScript** on the frontend, and pure **PHP 8.2+ with MySQL/MariaDB** on the backend.

---

## 🚀 How to Run Locally in XAMPP (`htdocs`)

### Option A: Automatic 1-Click Copy
1. Double-click `copy_to_htdocs.bat` (or run `./copy_to_htdocs.bat` in PowerShell/CMD).
2. Start **Apache** and **MySQL** in your XAMPP Control Panel.
3. Open your browser and visit: **`http://localhost/easyems/`**

### Option B: Manual Setup
1. Copy this entire `easyems` folder into your XAMPP web directory:
   - Path: `C:\xampp\htdocs\easyems\` (or `C:\xamppp\htdocs\easyems\`)
2. Ensure MySQL is running on `127.0.0.1:3306` (default user: `root`, no password).
3. Import or initialize the database:
   ```bash
   cd C:\xampp\htdocs\easyems\backend
   php seed.php
   ```
4. Open your browser at:
   - **`http://localhost/easyems/`** (or `http://localhost/easyems/frontend/login.html`)

---

## 💻 Standalone Dev Server (Without Apache)
If running without Apache, you can start the PHP built-in web server:

```bash
cd backend
php -S 127.0.0.1:8000 -t public
```
Then open `frontend/login.html` directly or host it on any static server (or VS Code Live Server).

---

## 🔑 Default Administrator Login Credentials
- **Role**: Administrator
- **Email**: `admin@easyems.com`
- **Password**: `Admin@123456`

---

## 📂 Project Architecture

```
easyems/
├── copy_to_htdocs.bat         # 1-click installer to XAMPP htdocs
├── index.html                 # Root web entry redirector
├── frontend/                  # Vanilla HTML/CSS/JS Frontend
│   ├── css/style.css          # Design system & responsive styles
│   ├── js/api.js              # Central API client & dynamic base URL resolver
│   ├── js/auth.js             # Role guards, navigation builder, notifications
│   ├── index.html             # Smart auth redirector
│   ├── login.html             # Dual-tab login (Admin / Employee)
│   ├── signup.html            # Public employee registration
│   ├── pending-approval.html  # Status waiting room
│   ├── admin-dashboard.html   # Executive KPIs & quick actions
│   ├── admin-employees.html   # Employee directory & approval queue
│   ├── admin-departments.html # Department management
│   ├── admin-attendance.html  # Timecard oversight & manual corrections
│   ├── admin-leave.html       # Leave approvals & policy quotas
│   ├── admin-payroll.html     # Monthly payroll execution & PDF payslips
│   ├── admin-documents.html   # Company policy & employee document manager
│   ├── admin-announcements.html # Notice bulletin & pins
│   ├── admin-holidays.html    # Company holiday calendar
│   ├── admin-requests.html    # Helpdesk ticket resolution
│   ├── admin-audit-log.html   # System activity audit trail
│   ├── admin-reports.html     # Visual charts & analytics (Chart.js)
│   ├── employee-dashboard.html# Employee workspace & check-in
│   ├── employee-attendance.html# Personal clock-in/out & timecard history
│   ├── employee-leave.html    # Leave application & balance tracker
│   ├── employee-payroll.html  # Salary structure & published PDF payslips
│   ├── employee-directory.html# Searchable coworker list
│   ├── employee-documents.html# Downloadable company & personal documents
│   ├── employee-requests.html # Support ticket tracker
│   ├── employee-profile.html  # Personal profile & self-service edits
│   └── employee-holidays.html # Annual holiday list
└── backend/                   # Pure PHP Backend
    ├── .env                   # Database & JWT configuration
    ├── composer.json          # Dependency specifications (FPDF, PHP-JWT)
    ├── seed.php               # Database migrator & sample seeder
    ├── sql/schema.sql         # Cumulative MySQL relational schema
    ├── public/
    │   ├── index.php          # Front controller & REST API router
    │   └── .htaccess          # Apache rewrite rules
    ├── uploads/               # Stored documents and generated PDF payslips
    └── src/
        ├── Database.php       # PDO Connection Singleton
        ├── Router.php         # Fast dynamic regex router
        ├── Middleware/        # Auth & Error handling
        ├── Utils/             # Response, JWT, Audit, Notify, PayslipPdf
        └── Controllers/       # 11 REST API controllers (15 feature modules)
```

---

## 🧪 Automated Testing
Run the comprehensive 91-test integration suite:

```bash
cd backend
php test_auth_module.php
php test_employee_module.php
php test_modules_03_04_05.php
php test_modules_06_07_08.php
php test_modules_09_10_11.php
php test_modules_12_13_14.php
php test_module_15.php
```
