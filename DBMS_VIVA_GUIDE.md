# CineMagic — DBMS Project Competition & Viva Guide

## 1. Project Overview
**CineMagic** is a production-grade Cinema Hall Ticket Booking System built on **MySQL / MariaDB (InnoDB)** and **PHP 8+ (PDO)**. It demonstrates real-world relational database design, strict 3NF normalization, ACID transactions, pessimistic concurrency control, triggers, stored procedures, stored functions, SQL views, and index-backed query optimization.

---

## 2. Relational Schema & Normalization Proof (1NF → 2NF → 3NF / BCNF)

The database contains **12 normalized InnoDB tables** (`utf8mb4_unicode_ci`):
1. `users` — PK `id`, UQ `email`, `loyalty_points`, auth lockout state
2. `movies` — PK `id`, movie metadata, poster & trailer URLs
3. `screens` — PK `id`, auditorium dimensions (`total_rows`, `seats_per_row`, `aisle_after`)
4. `shows` — PK `id`, FK `movie_id`, FK `screen_id`, `show_time`, `price`
5. `bookings` — PK `id`, UQ `booking_code`, UQ `(user_id, request_token)`, FK `user_id`, FK `show_id`, `snacks_total`, `discount_amount`, `promo_code`, `payment_method`, `total_amount`, `status`
6. `booking_seats` — PK `id`, FK `booking_id`, FK `show_id`, `seat_label`, `price`, `active`, **UQ `(show_id, seat_label, active)`**
7. `snacks` — PK `id`, cinema food & combo catalog
8. `booking_snacks` — PK `id`, FK `booking_id`, FK `snack_id`, `qty`, `unit_price`
9. `coupons` — PK `id`, UQ `code`, `discount_type`, `discount_value`, `min_amount`, `max_discount`, `expires_at`
10. `reviews` — PK `id`, FK `movie_id`, FK `user_id`, `rating`, `comment`, **UQ `(movie_id, user_id)`**
11. `watchlist` — PK `id`, FK `user_id`, FK `movie_id`, **UQ `(user_id, movie_id)`**
12. `audit_log` — PK `id`, FK `user_id`, `action`, `details`, `ip`, `created_at`

### Normalization Proof
- **1NF (Atomic Values, No Repeating Groups):** Seats are NOT stored as a comma-separated string inside `bookings`; instead, each seat is an atomic row in `booking_seats`. Similarly, snacks are normalized into `booking_snacks` (resolving the M:N relationship between `bookings` and `snacks`).
- **2NF (No Partial Dependencies):** Every table uses a surrogate single-column primary key (`id`), eliminating partial dependencies on composite keys.
- **3NF (No Transitive Dependencies):** Movie title/duration live only in `movies` (not duplicated in `shows` or `bookings`); screen capacity lives in `screens`; user name/email live in `users`. Historical unit prices (`booking_seats.price`, `booking_snacks.unit_price`) are intentionally snapshotted at purchase time so future price edits never corrupt historical financial reports.

---

## 3. ACID Properties & Concurrency Control (How Double-Booking Is Impossible)

When two users click **Pay & Confirm** for the exact same seat (`D5`) at the exact same millisecond:
1. **Atomicity (`START TRANSACTION` / `COMMIT` / `ROLLBACK`):** Inserting `bookings`, all `booking_seats`, and `booking_snacks` happens inside one atomic transaction. If even 1 of 4 seats fails, the entire booking rolls back — zero orphan rows.
2. **Consistency (Composite Unique Index + Foreign Keys + Triggers):**
   - `UNIQUE KEY uniq_active_seat (show_id, seat_label, active)` guarantees only ONE row with `active = 1` can ever exist for `(show_id, seat_label)`.
   - When a booking is cancelled, `active` is set to `NULL` (since SQL allows multiple `NULL`s in a unique index), freeing the seat for re-booking while preserving complete historical audit data!
3. **Isolation (`SELECT ... FOR UPDATE`):** Inside `book.php`, the show row is locked with `FOR UPDATE` to re-verify show status & cutoff before writing.
4. **Durability (InnoDB Engine):** Committed bookings persist safely to InnoDB redo logs & tablespaces.
5. **Idempotency (Duplicate-Submit Protection):** `UNIQUE KEY uniq_user_token (user_id, request_token)` prevents double-charging if a user double-clicks or refreshes during checkout.

---

## 4. Advanced DBMS Objects Implemented

| Object Type | Name | Purpose |
| --- | --- | --- |
| **Trigger** | `trg_shows_validate_price` | `BEFORE INSERT ON shows`: blocks `price <= 0` using `SIGNAL SQLSTATE '45000'` |
| **Trigger** | `trg_reviews_validate_rating` | `BEFORE INSERT ON reviews`: enforces `1 <= rating <= 5` at DB level |
| **Trigger** | `trg_bookings_after_insert` | `AFTER INSERT ON bookings`: automatically credits Magic Loyalty Points (`FLOOR(total_amount / 100)`) |
| **Trigger** | `trg_bookings_after_update_cancel` | `AFTER UPDATE ON bookings`: automatically sets `booking_seats.active = NULL` & adjusts loyalty points on cancellation |
| **Stored Function** | `fn_show_occupancy_pct(show_id)` | Computes live occupancy % for any show inside SQL queries & views |
| **Stored Procedure** | `sp_cancel_booking(booking_id, actor_id)` | Atomic cancellation with `FOR UPDATE`, `EXIT HANDLER` rollback, trigger fire, and audit logging |
| **Stored Procedure** | `sp_movie_analytics(movie_id)` | Single-call movie performance metrics (shows, tickets, revenue, avg rating) |
| **View** | `v_movie_boxoffice` | Live box-office leaderboard across active movies |
| **View** | `v_show_availability` | Live upcoming show capacity, seats left, and `fn_show_occupancy_pct()` |
| **View** | `v_customer_loyalty` | Live customer lifetime spend, Magic Points, and tier (`Bronze` / `Silver` / `Gold` / `Platinum`) |

---

## 5. Top 12 Judge Viva Questions & Winning Answers

1. **Q: How do you prevent two users from booking the same seat simultaneously?**
   *A:* We combine InnoDB transactions (`BEGIN`/`COMMIT`/`ROLLBACK`), row-level locking (`SELECT ... FOR UPDATE`), and a database-level composite unique index `uniq_active_seat(show_id, seat_label, active)`. Even under race conditions, MySQL rejects the second insert with `SQLSTATE 23000`, rolls back cleanly, and restores the user's remaining seats. *(Show live demo in **Admin → DBMS Lab**!)*
2. **Q: Why use `active = 1` / `NULL` instead of deleting cancelled seats?**
   *A:* In MySQL/InnoDB, multiple `NULL` values are allowed in a `UNIQUE` index, whereas only one `1` is allowed. Setting `active = NULL` frees the seat for future customers while preserving historical cancellation records for audit & reporting!
3. **Q: Why did you store `price` in `booking_seats` when `shows` already has a `price` column?**
   *A:* First, we support tiered seat pricing (Classic, Prime, Recliner VIP). Second, snapshotting the paid price at booking time guarantees historical revenue reports stay accurate even if an admin changes show prices later.
4. **Q: Explain how your project prevents SQL Injection.**
   *A:* 100% of queries use **PDO Prepared Statements** with `PDO::ATTR_EMULATE_PREPARES => false`, separating SQL code from user data. Even our Custom Report Builder (`includes/query_builder.php`) uses strict field/operator whitelists and bound parameters.
5. **Q: Show me a Trigger working live.**
   *A:* Open **Admin → DBMS Lab** and click **"Run Live Trigger Price-Guard Test"** — MySQL's `trg_shows_validate_price` immediately raises `SQLSTATE 45000`. Also, booking a ticket automatically increments `users.loyalty_points` via `trg_bookings_after_insert`.
6. **Q: Where do you use Stored Procedures and Views?**
   *A:* `my-tickets.php` reads the user's Loyalty Tier from `v_customer_loyalty` and calls `CALL sp_cancel_booking()` for self-cancellation. **Admin → DBMS Lab** calls `CALL sp_movie_analytics()` and queries `v_movie_boxoffice`.
7. **Q: How are your queries optimized?**
   *A:* Strategic B-Tree indexes (`idx_shows_movie_time`, `idx_shows_time`, `uniq_active_seat`, `idx_b_user`, `idx_b_created`) avoid full table scans. You can inspect live `EXPLAIN` plans directly inside **Admin → DBMS Lab**.
8. **Q: Why InnoDB instead of MyISAM?**
   *A:* InnoDB supports ACID transactions, row-level locking (`FOR UPDATE`), and Foreign Key referential integrity — all critical for concurrent ticket booking.
9. **Q: What happens if a user double-clicks the Pay button?**
   *A:* Each seat page generates a cryptographic `request_token`. `UNIQUE KEY uniq_user_token(user_id, request_token)` catches duplicate submissions and redirects cleanly to the existing ticket instead of creating a second booking.
10. **Q: How are `bookings` and `snacks` modeled?**
    *A:* It's a Many-to-Many (M:N) relationship resolved via the junction table `booking_snacks(booking_id, snack_id, qty, unit_price)`.
11. **Q: How do you handle midnight shows (e.g., 12:30 AM)?**
    *A:* Shows between `00:00` and `04:59` are grouped under the previous cinema day so late-night viewers see `"Tonight 12:30 AM"` naturally while storing exact `DATETIME` in `+05:30` (`Asia/Kolkata`).
12. **Q: Can you export reports safely to Excel without CSV Injection?**
    *A:* Yes! `admin/export.php` streams UTF-8 BOM CSV files and neutralizes formula-leading characters (`=`, `+`, `-`, `@`).
