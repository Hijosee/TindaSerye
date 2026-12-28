# TindaTrack Phase 1

Local PHP/MySQL inventory app for XAMPP. It stores products and a stock movement ledger; each product's current stock is calculated from its stock-in and stock-out entries.

## Setup

1. Keep the project folder at `C:\xampp\htdocs\TindaSerye`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Open phpMyAdmin at `http://localhost/phpmyadmin`, choose **Import**, and import `database.sql`.
4. Check `php/config/config.php`. The defaults match a standard XAMPP installation (`root`, no password); these are the MySQL connection credentials, not your app sign-in.
5. Open `http://localhost/TindaSerye/`. Sign in with an account in the database's `users` table; a successful sign-in opens `dashboard.php`.

On a fresh database, open `http://localhost/TindaSerye/setup_database.php`, then choose **Set up accounts** to create `adminjose` and `adminjoy` as administrators and `user` as a regular account. Choose a separate password of at least 10 characters for each. Passwords are stored as PHP password hashes in `users.password_hash`. Existing databases gain the `role` column without deleting account data. The older `register.php` page remains available for creating a first regular account.

Bootstrap 5.3.3 and the app styling are served from `php/public/assets`, so the interface does not need an internet connection. The login session protects the dashboard and the legacy `php/public/index.php` URL. Use **Logout** to end the session.

## Phase 1 behavior

- Add products with category, unit, cost and selling price, reorder level, and optional opening stock.
- Edit product details. Stock is changed only through stock movements.
- Record stock in and stock out with an optional note. Stock out is blocked when it exceeds the available balance.
- See current quantities, low-stock flags, and the latest 12 ledger entries.

Do not delete stock movement rows manually: the ledger is the source of each product's current stock.
