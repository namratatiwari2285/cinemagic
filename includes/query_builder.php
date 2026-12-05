<?php
/**
 * Whitelist-based query & report builder engine.
 * Translates validated UI rule arrays into parameterized SQL queries (WHERE + HAVING).
 * Browser inputs are strictly matched against server-side whitelists; raw SQL is never accepted.
 */

require_once __DIR__ . '/db.php';

class QueryBuilderException extends InvalidArgumentException {}

function qb_operators(): array
{
    return [
        'starts'   => ['label' => 'starts with',  'types' => ['text']],
        'contains' => ['label' => 'contains',     'types' => ['text']],
        'ends'     => ['label' => 'ends with',    'types' => ['text']],
        'eq'       => ['label' => 'equals',       'types' => ['text', 'number', 'date', 'datetime', 'enum']],
        'ne'       => ['label' => 'not equal',    'types' => ['text', 'number', 'date', 'datetime', 'enum']],
        'gt'       => ['label' => 'greater than', 'types' => ['number', 'date', 'datetime']],
        'lt'       => ['label' => 'less than',    'types' => ['number', 'date', 'datetime']],
        'gte'      => ['label' => 'at least',     'types' => ['number', 'date', 'datetime']],
        'lte'      => ['label' => 'at most',      'types' => ['number', 'date', 'datetime']],
        'between'  => ['label' => 'between',      'types' => ['number', 'date', 'datetime']],
    ];
}

/**
 * Master whitelist definition for each supported dataset.
 * Adding a new queryable field requires adding one line to 'fields'.
 */
function qb_datasets(): array
{
    return [
        'users' => [
            'label' => 'Users',
            'select' => "u.id, u.name, u.email, u.role, u.is_blocked, u.failed_logins, u.locked_until, u.created_at,
                CASE
                  WHEN u.is_blocked = 1 THEN 'blocked'
                  WHEN u.locked_until IS NOT NULL AND u.locked_until > NOW() THEN 'locked'
                  ELSE 'active'
                END AS account_status,
                COUNT(CASE WHEN b.status = 'confirmed' THEN 1 END) AS bookings_count,
                COALESCE(SUM(CASE WHEN b.status = 'confirmed' THEN b.total_amount ELSE 0 END), 0) AS total_spent",
            'from' => 'FROM users u LEFT JOIN bookings b ON b.user_id = u.id',
            'group_by' => 'GROUP BY u.id, u.name, u.email, u.role, u.is_blocked, u.failed_logins, u.locked_until, u.created_at',
            'default_sort' => 'created_at',
            'default_dir' => 'DESC',
            'fields' => [
                'id'             => ['sql' => 'u.id', 'type' => 'number', 'agg' => false, 'label' => 'User ID'],
                'name'           => ['sql' => 'u.name', 'type' => 'text', 'agg' => false, 'label' => 'Name'],
                'email'          => ['sql' => 'u.email', 'type' => 'text', 'agg' => false, 'label' => 'Email'],
                'role'           => ['sql' => 'u.role', 'type' => 'enum', 'agg' => false, 'label' => 'Role', 'options' => ['user' => 'User', 'admin' => 'Admin']],
                'status'         => ['sql' => "CASE WHEN u.is_blocked = 1 THEN 'blocked' WHEN u.locked_until IS NOT NULL AND u.locked_until > NOW() THEN 'locked' ELSE 'active' END", 'type' => 'enum', 'agg' => false, 'label' => 'Status', 'options' => ['active' => 'Active', 'blocked' => 'Blocked', 'locked' => 'Locked']],
                'created_at'     => ['sql' => 'u.created_at', 'type' => 'datetime', 'agg' => false, 'label' => 'Joined Date'],
                'bookings_count' => ['sql' => "COUNT(CASE WHEN b.status = 'confirmed' THEN 1 END)", 'type' => 'number', 'agg' => true, 'label' => 'Confirmed Bookings'],
                'total_spent'    => ['sql' => "COALESCE(SUM(CASE WHEN b.status = 'confirmed' THEN b.total_amount ELSE 0 END), 0)", 'type' => 'number', 'agg' => true, 'label' => 'Total Spent (₹)'],
            ],
            'export_columns' => [
                'id' => 'ID', 'name' => 'Name', 'email' => 'Email', 'role' => 'Role',
                'account_status' => 'Status', 'bookings_count' => 'Confirmed Bookings',
                'total_spent' => 'Total Spent', 'created_at' => 'Joined At',
            ],
        ],

        'bookings' => [
            'label' => 'Bookings',
            'select' => "b.id, b.booking_code, b.user_id, b.show_id, b.total_amount, b.status, b.created_at, b.cancelled_at,
                u.name AS user_name, u.email AS user_email,
                s.show_time, m.id AS movie_id, m.title AS movie_title, sc.name AS screen_name,
                COUNT(bs.id) AS seats_count,
                GROUP_CONCAT(bs.seat_label ORDER BY bs.seat_label SEPARATOR ', ') AS seats_list",
            'from' => 'FROM bookings b
                INNER JOIN users u ON u.id = b.user_id
                INNER JOIN shows s ON s.id = b.show_id
                INNER JOIN movies m ON m.id = s.movie_id
                INNER JOIN screens sc ON sc.id = s.screen_id
                LEFT JOIN booking_seats bs ON bs.booking_id = b.id',
            'group_by' => 'GROUP BY b.id, b.booking_code, b.user_id, b.show_id, b.total_amount, b.status, b.created_at, b.cancelled_at, u.name, u.email, s.show_time, m.id, m.title, sc.name',
            'default_sort' => 'created_at',
            'default_dir' => 'DESC',
            'fields' => [
                'id'           => ['sql' => 'b.id', 'type' => 'number', 'agg' => false, 'label' => 'Booking ID'],
                'booking_code' => ['sql' => 'b.booking_code', 'type' => 'text', 'agg' => false, 'label' => 'Booking Code'],
                'user_name'    => ['sql' => 'u.name', 'type' => 'text', 'agg' => false, 'label' => 'Customer Name'],
                'user_email'   => ['sql' => 'u.email', 'type' => 'text', 'agg' => false, 'label' => 'Customer Email'],
                'movie_title'  => ['sql' => 'm.title', 'type' => 'text', 'agg' => false, 'label' => 'Movie'],
                'screen_name'  => ['sql' => 'sc.name', 'type' => 'text', 'agg' => false, 'label' => 'Screen'],
                'status'       => ['sql' => 'b.status', 'type' => 'enum', 'agg' => false, 'label' => 'Status', 'options' => ['confirmed' => 'Confirmed', 'cancelled' => 'Cancelled']],
                'total_amount' => ['sql' => 'b.total_amount', 'type' => 'number', 'agg' => false, 'label' => 'Amount (₹)'],
                'show_time'    => ['sql' => 's.show_time', 'type' => 'datetime', 'agg' => false, 'label' => 'Show Date'],
                'created_at'   => ['sql' => 'b.created_at', 'type' => 'datetime', 'agg' => false, 'label' => 'Booked Date'],
                'seats_count'  => ['sql' => 'COUNT(bs.id)', 'type' => 'number', 'agg' => true, 'label' => 'Seats Count'],
            ],
            'export_columns' => [
                'booking_code' => 'Code', 'user_name' => 'Customer', 'user_email' => 'Email',
                'movie_title' => 'Movie', 'screen_name' => 'Screen', 'show_time' => 'Showtime',
                'seats_list' => 'Seats', 'seats_count' => 'Ticket Count',
                'total_amount' => 'Amount', 'status' => 'Status', 'created_at' => 'Booked At',
            ],
        ],

        'shows' => [
            'label' => 'Shows',
            'select' => "s.id, s.movie_id, s.screen_id, s.show_time, s.price, s.is_active,
                m.title AS movie_title, m.duration_min, m.is_active AS movie_active,
                sc.name AS screen_name, (sc.total_rows * sc.seats_per_row) AS capacity,
                COUNT(bs.id) AS sold_seats,
                ROUND((COUNT(bs.id) * 100.0) / GREATEST(sc.total_rows * sc.seats_per_row, 1), 1) AS occupancy_pct,
                COALESCE(SUM(bs.price), 0) AS revenue",
            'from' => "FROM shows s
                INNER JOIN movies m ON m.id = s.movie_id
                INNER JOIN screens sc ON sc.id = s.screen_id
                LEFT JOIN bookings b ON b.show_id = s.id AND b.status = 'confirmed'
                LEFT JOIN booking_seats bs ON bs.booking_id = b.id AND bs.active = 1",
            'group_by' => 'GROUP BY s.id, s.movie_id, s.screen_id, s.show_time, s.price, s.is_active, m.title, m.duration_min, m.is_active, sc.name, sc.total_rows, sc.seats_per_row',
            'default_sort' => 'show_time',
            'default_dir' => 'DESC',
            'fields' => [
                'id'            => ['sql' => 's.id', 'type' => 'number', 'agg' => false, 'label' => 'Show ID'],
                'movie_id'      => ['sql' => 's.movie_id', 'type' => 'number', 'agg' => false, 'label' => 'Movie ID'],
                'screen_id'     => ['sql' => 's.screen_id', 'type' => 'number', 'agg' => false, 'label' => 'Screen ID'],
                'movie_title'   => ['sql' => 'm.title', 'type' => 'text', 'agg' => false, 'label' => 'Movie'],
                'screen_name'   => ['sql' => 'sc.name', 'type' => 'text', 'agg' => false, 'label' => 'Screen'],
                'show_time'     => ['sql' => 's.show_time', 'type' => 'datetime', 'agg' => false, 'label' => 'Show Date'],
                'price'         => ['sql' => 's.price', 'type' => 'number', 'agg' => false, 'label' => 'Ticket Price (₹)'],
                'is_active'     => ['sql' => 's.is_active', 'type' => 'enum', 'agg' => false, 'label' => 'Status', 'options' => ['1' => 'Active', '0' => 'Cancelled']],
                'sold_seats'    => ['sql' => 'COUNT(bs.id)', 'type' => 'number', 'agg' => true, 'label' => 'Seats Sold'],
                'capacity'      => ['sql' => '(sc.total_rows * sc.seats_per_row)', 'type' => 'number', 'agg' => false, 'label' => 'Capacity'],
                'occupancy_pct' => ['sql' => 'ROUND((COUNT(bs.id) * 100.0) / GREATEST(sc.total_rows * sc.seats_per_row, 1), 1)', 'type' => 'number', 'agg' => true, 'label' => 'Occupancy %'],
                'revenue'       => ['sql' => 'COALESCE(SUM(bs.price), 0)', 'type' => 'number', 'agg' => true, 'label' => 'Revenue (₹)'],
            ],
            'export_columns' => [
                'id' => 'Show ID', 'movie_title' => 'Movie', 'screen_name' => 'Screen',
                'show_time' => 'Showtime', 'price' => 'Price', 'sold_seats' => 'Sold',
                'capacity' => 'Capacity', 'occupancy_pct' => 'Occupancy %', 'revenue' => 'Revenue',
                'is_active' => 'Active (1/0)',
            ],
        ],

        'movies' => [
            'label' => 'Movies',
            'select' => "m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.poster_url, m.release_date, m.is_active, m.created_at,
                COUNT(DISTINCT s.id) AS shows_count,
                COUNT(bs.id) AS tickets_sold,
                COALESCE(SUM(bs.price), 0) AS revenue",
            'from' => "FROM movies m
                LEFT JOIN shows s ON s.movie_id = m.id
                LEFT JOIN bookings b ON b.show_id = s.id AND b.status = 'confirmed'
                LEFT JOIN booking_seats bs ON bs.booking_id = b.id AND bs.active = 1",
            'group_by' => 'GROUP BY m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.poster_url, m.release_date, m.is_active, m.created_at',
            'default_sort' => 'id',
            'default_dir' => 'DESC',
            'fields' => [
                'id'           => ['sql' => 'm.id', 'type' => 'number', 'agg' => false, 'label' => 'Movie ID'],
                'title'        => ['sql' => 'm.title', 'type' => 'text', 'agg' => false, 'label' => 'Title'],
                'genre'        => ['sql' => 'm.genre', 'type' => 'text', 'agg' => false, 'label' => 'Genre'],
                'language'     => ['sql' => 'm.language', 'type' => 'text', 'agg' => false, 'label' => 'Language'],
                'duration_min' => ['sql' => 'm.duration_min', 'type' => 'number', 'agg' => false, 'label' => 'Duration (min)'],
                'rating'       => ['sql' => 'm.rating', 'type' => 'text', 'agg' => false, 'label' => 'Rating'],
                'release_date' => ['sql' => 'm.release_date', 'type' => 'date', 'agg' => false, 'label' => 'Release Date'],
                'is_active'    => ['sql' => 'm.is_active', 'type' => 'enum', 'agg' => false, 'label' => 'Status', 'options' => ['1' => 'Active', '0' => 'Inactive']],
                'shows_count'  => ['sql' => 'COUNT(DISTINCT s.id)', 'type' => 'number', 'agg' => true, 'label' => 'Total Shows'],
                'tickets_sold' => ['sql' => 'COUNT(bs.id)', 'type' => 'number', 'agg' => true, 'label' => 'Tickets Sold'],
                'revenue'      => ['sql' => 'COALESCE(SUM(bs.price), 0)', 'type' => 'number', 'agg' => true, 'label' => 'Revenue (₹)'],
            ],
            'export_columns' => [
                'id' => 'ID', 'title' => 'Title', 'genre' => 'Genre', 'language' => 'Language',
                'duration_min' => 'Duration', 'rating' => 'Rating', 'release_date' => 'Release Date',
                'is_active' => 'Active (1/0)', 'shows_count' => 'Shows', 'tickets_sold' => 'Tickets Sold',
                'revenue' => 'Revenue',
            ],
        ],

        'audit' => [
            'label' => 'Audit Log',
            'select' => 'a.id, a.user_id, a.action, a.details, a.ip, a.created_at, u.name AS user_name, u.email AS user_email',
            'from' => 'FROM audit_log a LEFT JOIN users u ON u.id = a.user_id',
            'group_by' => '',
            'default_sort' => 'created_at',
            'default_dir' => 'DESC',
            'fields' => [
                'id'         => ['sql' => 'a.id', 'type' => 'number', 'agg' => false, 'label' => 'Log ID'],
                'user_name'  => ['sql' => 'u.name', 'type' => 'text', 'agg' => false, 'label' => 'User'],
                'action'     => ['sql' => 'a.action', 'type' => 'text', 'agg' => false, 'label' => 'Action'],
                'details'    => ['sql' => 'a.details', 'type' => 'text', 'agg' => false, 'label' => 'Details'],
                'ip'         => ['sql' => 'a.ip', 'type' => 'text', 'agg' => false, 'label' => 'IP Address'],
                'created_at' => ['sql' => 'a.created_at', 'type' => 'datetime', 'agg' => false, 'label' => 'Timestamp'],
            ],
            'export_columns' => [
                'id' => 'ID', 'created_at' => 'Timestamp', 'user_name' => 'User',
                'user_email' => 'Email', 'action' => 'Action', 'details' => 'Details', 'ip' => 'IP',
            ],
        ],

        'screens' => [
            'label' => 'Screens',
            'select' => "sc.id, sc.name, sc.total_rows, sc.seats_per_row, sc.aisle_after,
                (sc.total_rows * sc.seats_per_row) AS capacity,
                COUNT(DISTINCT CASE WHEN s.is_active = 1 AND s.show_time > NOW() THEN s.id END) AS upcoming_shows",
            'from' => 'FROM screens sc LEFT JOIN shows s ON s.screen_id = sc.id',
            'group_by' => 'GROUP BY sc.id, sc.name, sc.total_rows, sc.seats_per_row, sc.aisle_after',
            'default_sort' => 'id',
            'default_dir' => 'ASC',
            'fields' => [
                'id'            => ['sql' => 'sc.id', 'type' => 'number', 'agg' => false, 'label' => 'Screen ID'],
                'name'          => ['sql' => 'sc.name', 'type' => 'text', 'agg' => false, 'label' => 'Screen Name'],
                'total_rows'    => ['sql' => 'sc.total_rows', 'type' => 'number', 'agg' => false, 'label' => 'Rows'],
                'seats_per_row' => ['sql' => 'sc.seats_per_row', 'type' => 'number', 'agg' => false, 'label' => 'Seats / Row'],
                'capacity'      => ['sql' => '(sc.total_rows * sc.seats_per_row)', 'type' => 'number', 'agg' => false, 'label' => 'Capacity'],
            ],
            'export_columns' => [
                'id' => 'ID', 'name' => 'Name', 'total_rows' => 'Rows',
                'seats_per_row' => 'Seats Per Row', 'aisle_after' => 'Aisle After',
                'capacity' => 'Capacity', 'upcoming_shows' => 'Upcoming Shows',
            ],
        ],
    ];
}

/**
 * Validates YYYY-MM-DD strictly.
 */
function qb_valid_date(string $val): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $val);
    return $d !== false && $d->format('Y-m-d') === $val;
}

/**
 * Builds SQL + bound parameters from whitelisted dataset + rules.
 * Throws QueryBuilderException (HTTP 400) on tampered/invalid fields, operators, or value types.
 */
function qb_build(string $datasetKey, array $rules, string $sortKey = '', string $sortDir = 'DESC', int $perPage = 25, int $page = 1): array
{
    $datasets = qb_datasets();
    if (!isset($datasets[$datasetKey])) {
        throw new QueryBuilderException('Invalid rule: unknown dataset.');
    }
    $ds = $datasets[$datasetKey];
    $fields = $ds['fields'];
    $ops = qb_operators();

    $whereClauses = [];
    $whereParams = [];
    $havingClauses = [];
    $havingParams = [];
    $notices = [];

    foreach ($rules as $rule) {
        if (!is_array($rule)) {
            throw new QueryBuilderException('Invalid rule format.');
        }
        $fieldKey = trim((string)($rule['field'] ?? ''));
        $opKey = trim((string)($rule['op'] ?? ''));
        $val1 = trim((string)($rule['val'] ?? ''));
        $val2 = trim((string)($rule['val2'] ?? ''));

        // Ignore completely empty rule rows
        if ($val1 === '' && $val2 === '') {
            continue;
        }
        if ($fieldKey === '' || !isset($fields[$fieldKey])) {
            throw new QueryBuilderException('Invalid rule: unknown field.');
        }
        if ($opKey === '' || !isset($ops[$opKey])) {
            throw new QueryBuilderException('Invalid rule: unknown operator.');
        }

        $fieldDef = $fields[$fieldKey];
        $type = $fieldDef['type'];
        if (!in_array($type, $ops[$opKey]['types'], true)) {
            throw new QueryBuilderException('Invalid rule: operator "' . $opKey . '" not allowed for ' . $fieldDef['label'] . '.');
        }

        // Handle partial between cleanly
        if ($opKey === 'between') {
            if ($val1 !== '' && $val2 === '') {
                $opKey = 'gte';
            } elseif ($val1 === '' && $val2 !== '') {
                $opKey = 'lte';
                $val1 = $val2;
                $val2 = '';
            }
        } elseif ($val1 === '') {
            continue;
        }

        // Validate value types
        $validateTyped = static function (string $v, string $t, array $def) {
            if ($t === 'number') {
                if (!is_numeric($v)) {
                    throw new QueryBuilderException('Invalid rule: "' . $def['label'] . '" requires a numeric value.');
                }
                return $v + 0;
            }
            if ($t === 'date' || $t === 'datetime') {
                if (!qb_valid_date($v)) {
                    throw new QueryBuilderException('Invalid rule: "' . $def['label'] . '" requires a valid date (YYYY-MM-DD).');
                }
                return $v;
            }
            if ($t === 'enum') {
                $allowed = array_keys($def['options'] ?? []);
                if (!in_array($v, $allowed, true)) {
                    throw new QueryBuilderException('Invalid rule: invalid option for "' . $def['label'] . '".');
                }
                return $v;
            }
            return $v;
        };

        $v1 = $validateTyped($val1, $type, $fieldDef);
        $v2 = ($opKey === 'between') ? $validateTyped($val2, $type, $fieldDef) : null;

        if ($opKey === 'between' && $v1 > $v2) {
            [$v1, $v2] = [$v2, $v1];
            $notices[] = 'Swapped inverted range values for "' . $fieldDef['label'] . '".';
        }

        $sqlExpr = $fieldDef['sql'];
        $clause = '';
        $params = [];

        if ($type === 'text') {
            $escaped = addcslashes((string)$v1, '%_\\');
            switch ($opKey) {
                case 'starts':
                    $clause = "$sqlExpr LIKE ? ESCAPE '\\\\'";
                    $params[] = $escaped . '%';
                    break;
                case 'contains':
                    $clause = "$sqlExpr LIKE ? ESCAPE '\\\\'";
                    $params[] = '%' . $escaped . '%';
                    break;
                case 'ends':
                    $clause = "$sqlExpr LIKE ? ESCAPE '\\\\'";
                    $params[] = '%' . $escaped;
                    break;
                case 'eq':
                    $clause = "$sqlExpr = ?";
                    $params[] = (string)$v1;
                    break;
                case 'ne':
                    $clause = "$sqlExpr <> ?";
                    $params[] = (string)$v1;
                    break;
            }
        } elseif ($type === 'datetime') {
            switch ($opKey) {
                case 'eq':
                    $clause = "($sqlExpr >= ? AND $sqlExpr <= ?)";
                    $params[] = $v1 . ' 00:00:00';
                    $params[] = $v1 . ' 23:59:59';
                    break;
                case 'ne':
                    $clause = "($sqlExpr < ? OR $sqlExpr > ?)";
                    $params[] = $v1 . ' 00:00:00';
                    $params[] = $v1 . ' 23:59:59';
                    break;
                case 'gt':
                    $clause = "$sqlExpr > ?";
                    $params[] = $v1 . ' 23:59:59';
                    break;
                case 'gte':
                    $clause = "$sqlExpr >= ?";
                    $params[] = $v1 . ' 00:00:00';
                    break;
                case 'lt':
                    $clause = "$sqlExpr < ?";
                    $params[] = $v1 . ' 00:00:00';
                    break;
                case 'lte':
                    $clause = "$sqlExpr <= ?";
                    $params[] = $v1 . ' 23:59:59';
                    break;
                case 'between':
                    $clause = "($sqlExpr >= ? AND $sqlExpr <= ?)";
                    $params[] = $v1 . ' 00:00:00';
                    $params[] = $v2 . ' 23:59:59';
                    break;
            }
        } else {
            // number, date, enum
            switch ($opKey) {
                case 'eq':      $clause = "$sqlExpr = ?"; $params[] = $v1; break;
                case 'ne':      $clause = "$sqlExpr <> ?"; $params[] = $v1; break;
                case 'gt':      $clause = "$sqlExpr > ?"; $params[] = $v1; break;
                case 'lt':      $clause = "$sqlExpr < ?"; $params[] = $v1; break;
                case 'gte':     $clause = "$sqlExpr >= ?"; $params[] = $v1; break;
                case 'lte':     $clause = "$sqlExpr <= ?"; $params[] = $v1; break;
                case 'between': $clause = "($sqlExpr BETWEEN ? AND ?)"; $params[] = $v1; $params[] = $v2; break;
            }
        }

        if (!empty($fieldDef['agg'])) {
            $havingClauses[] = $clause;
            array_push($havingParams, ...$params);
        } else {
            $whereClauses[] = $clause;
            array_push($whereParams, ...$params);
        }
    }

    if ($sortKey === '') {
        $sortKey = $ds['default_sort'];
    } elseif (!isset($fields[$sortKey])) {
        throw new QueryBuilderException('Invalid rule: unknown sort field.');
    }

    $dir = strtoupper($sortDir) === 'ASC' ? 'ASC' : 'DESC';
    $perPage = max(10, min(100, (int)$perPage));
    $page = max(1, (int)$page);
    $offset = ($page - 1) * $perPage;

    $whereSql = !empty($whereClauses) ? (' WHERE ' . implode(' AND ', $whereClauses)) : '';
    $groupSql = $ds['group_by'] !== '' ? (' ' . $ds['group_by']) : '';
    $havingSql = !empty($havingClauses) ? (' HAVING ' . implode(' AND ', $havingClauses)) : '';
    $orderExpr = $fields[$sortKey]['agg'] ? $sortKey : $fields[$sortKey]['sql'];
    $orderSql = " ORDER BY $orderExpr $dir";

    $baseBody = $ds['from'] . $whereSql . $groupSql . $havingSql;
    $allParams = array_merge($whereParams, $havingParams);

    $dataSql = 'SELECT ' . $ds['select'] . ' ' . $baseBody . $orderSql;
    $countSql = 'SELECT COUNT(*) FROM (SELECT 1 ' . $baseBody . ') AS qb_count_sub';

    return [
        'dataset'    => $datasetKey,
        'data_sql'   => $dataSql,
        'count_sql'  => $countSql,
        'params'     => $allParams,
        'per_page'   => $perPage,
        'page'       => $page,
        'offset'     => $offset,
        'sort'       => $sortKey,
        'dir'        => $dir,
        'notices'    => $notices,
    ];
}

/**
 * Executes a built query with pagination and returns rows, total count, and notices.
 */
function qb_execute(PDO $pdo, string $datasetKey, array $rules, string $sortKey = '', string $sortDir = 'DESC', int $perPage = 25, int $page = 1): array
{
    $built = qb_build($datasetKey, $rules, $sortKey, $sortDir, $perPage, $page);

    $cStmt = $pdo->prepare($built['count_sql']);
    $cStmt->execute($built['params']);
    $total = (int)$cStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($total / $built['per_page']));
    $page = min($built['page'], $totalPages);
    $offset = ($page - 1) * $built['per_page'];

    $sql = $built['data_sql'] . ' LIMIT ' . (int)$built['per_page'] . ' OFFSET ' . (int)$offset;
    $dStmt = $pdo->prepare($sql);
    $dStmt->execute($built['params']);
    $rows = $dStmt->fetchAll();

    return [
        'rows'        => $rows,
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $built['per_page'],
        'total_pages' => $totalPages,
        'sort'        => $built['sort'],
        'dir'         => $built['dir'],
        'notices'     => $built['notices'],
    ];
}

/**
 * Extracts rule arrays from query params `rules[i][field|op|val|val2]`.
 */
function qb_rules_from_request(array $src): array
{
    $raw = $src['rules'] ?? [];
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $r) {
        if (!is_array($r)) {
            throw new QueryBuilderException('Invalid rule format.');
        }
        $out[] = [
            'field' => (string)($r['field'] ?? ''),
            'op'    => (string)($r['op'] ?? ''),
            'val'   => (string)($r['val'] ?? ''),
            'val2'  => (string)($r['val2'] ?? ''),
        ];
    }
    return $out;
}

/**
 * Shared preset report definitions for admin/reports.php and admin/export.php.
 * Returns ['title', 'columns' => [key => label], 'money_cols' => [...], 'sql', 'params'].
 */
function qb_preset_report_query(string $reportKey, array $opts = []): array
{
    $from = trim((string)($opts['r_from'] ?? ''));
    $to = trim((string)($opts['r_to'] ?? ''));
    $includeCancelled = !empty($opts['include_cancelled']);
    $period = (string)($opts['period'] ?? 'day');
    if (!in_array($period, ['day', 'week', 'month'], true)) {
        $period = 'day';
    }
    $inactiveDays = max(1, min(3650, (int)($opts['days'] ?? 30)));

    if ($from !== '' && !qb_valid_date($from)) {
        throw new QueryBuilderException('Invalid rule: From date must be YYYY-MM-DD.');
    }
    if ($to !== '' && !qb_valid_date($to)) {
        throw new QueryBuilderException('Invalid rule: To date must be YYYY-MM-DD.');
    }
    if ($from !== '' && $to !== '' && $from > $to) {
        [$from, $to] = [$to, $from];
    }

    $statusFilter = $includeCancelled ? "b.status IN ('confirmed','cancelled')" : "b.status = 'confirmed'";
    $seatJoinFilter = $includeCancelled ? 'bs.booking_id = b.id' : 'bs.booking_id = b.id AND bs.active = 1';

    $dateWhereB = '';
    $dateParamsB = [];
    if ($from !== '') {
        $dateWhereB .= ' AND b.created_at >= ?';
        $dateParamsB[] = $from . ' 00:00:00';
    }
    if ($to !== '') {
        $dateWhereB .= ' AND b.created_at <= ?';
        $dateParamsB[] = $to . ' 23:59:59';
    }

    $dateWhereS = '';
    $dateParamsS = [];
    if ($from !== '') {
        $dateWhereS .= ' AND s.show_time >= ?';
        $dateParamsS[] = $from . ' 00:00:00';
    }
    if ($to !== '') {
        $dateWhereS .= ' AND s.show_time <= ?';
        $dateParamsS[] = $to . ' 23:59:59';
    }

    switch ($reportKey) {
        case 'sales_period':
            $bucketExpr = match ($period) {
                'week'  => "DATE_FORMAT(b.created_at, '%x-W%v')",
                'month' => "DATE_FORMAT(b.created_at, '%Y-%m')",
                default => 'DATE(b.created_at)',
            };
            return [
                'title'      => 'Sales by ' . ucfirst($period),
                'columns'    => ['period_label' => ucfirst($period), 'bookings_count' => 'Bookings', 'tickets_sold' => 'Tickets', 'revenue' => 'Revenue (₹)'],
                'money_cols' => ['revenue'],
                'sql'        => "SELECT $bucketExpr AS period_label,
                                        COUNT(DISTINCT b.id) AS bookings_count,
                                        COUNT(bs.id) AS tickets_sold,
                                        COALESCE(SUM(bs.price), 0) AS revenue
                                 FROM bookings b
                                 LEFT JOIN booking_seats bs ON $seatJoinFilter
                                 WHERE $statusFilter $dateWhereB
                                 GROUP BY period_label
                                 ORDER BY period_label DESC",
                'params'     => $dateParamsB,
            ];

        case 'movie_revenue':
            $statusFilter2 = $includeCancelled ? "b2.status IN ('confirmed','cancelled')" : "b2.status = 'confirmed'";
            return [
                'title'      => 'Movie-wise Revenue',
                'columns'    => ['title' => 'Movie', 'is_active' => 'Active', 'shows_count' => 'Shows', 'tickets_sold' => 'Tickets', 'avg_occ' => 'Avg Occupancy %', 'revenue' => 'Revenue (₹)'],
                'money_cols' => ['revenue'],
                'sql'        => "SELECT m.title,
                                        CASE WHEN m.is_active = 1 THEN 'Yes' ELSE 'No' END AS is_active,
                                        COUNT(DISTINCT s.id) AS shows_count,
                                        COUNT(bs.id) AS tickets_sold,
                                        ROUND(COALESCE(AVG(show_occ.occ), 0), 1) AS avg_occ,
                                        COALESCE(SUM(bs.price), 0) AS revenue
                                 FROM movies m
                                 LEFT JOIN shows s ON s.movie_id = m.id $dateWhereS
                                 LEFT JOIN bookings b ON b.show_id = s.id AND $statusFilter
                                 LEFT JOIN booking_seats bs ON $seatJoinFilter
                                 LEFT JOIN (
                                     SELECT s2.id AS sid,
                                            (COUNT(bs2.id) * 100.0 / GREATEST(sc2.total_rows * sc2.seats_per_row, 1)) AS occ
                                     FROM shows s2
                                     INNER JOIN screens sc2 ON sc2.id = s2.screen_id
                                     LEFT JOIN bookings b2 ON b2.show_id = s2.id AND $statusFilter2
                                     LEFT JOIN booking_seats bs2 ON bs2.booking_id = b2.id " . ($includeCancelled ? '' : 'AND bs2.active = 1') . "
                                     GROUP BY s2.id, sc2.total_rows, sc2.seats_per_row
                                 ) AS show_occ ON show_occ.sid = s.id
                                 GROUP BY m.id, m.title, m.is_active
                                 ORDER BY revenue DESC, tickets_sold DESC",
                'params'     => $dateParamsS,
            ];

        case 'show_occupancy':
            return [
                'title'      => 'Show Occupancy',
                'columns'    => ['movie_title' => 'Movie', 'screen_name' => 'Screen', 'show_time' => 'Showtime', 'sold' => 'Sold', 'capacity' => 'Capacity', 'occupancy_pct' => 'Occupancy %'],
                'money_cols' => [],
                'sql'        => "SELECT m.title AS movie_title, sc.name AS screen_name, s.show_time,
                                        COUNT(bs.id) AS sold,
                                        (sc.total_rows * sc.seats_per_row) AS capacity,
                                        ROUND((COUNT(bs.id) * 100.0) / GREATEST(sc.total_rows * sc.seats_per_row, 1), 1) AS occupancy_pct
                                 FROM shows s
                                 INNER JOIN movies m ON m.id = s.movie_id
                                 INNER JOIN screens sc ON sc.id = s.screen_id
                                 LEFT JOIN bookings b ON b.show_id = s.id AND $statusFilter
                                 LEFT JOIN booking_seats bs ON $seatJoinFilter
                                 WHERE 1=1 $dateWhereS
                                 GROUP BY s.id, m.title, sc.name, s.show_time, sc.total_rows, sc.seats_per_row
                                 ORDER BY s.show_time DESC",
                'params'     => $dateParamsS,
            ];

        case 'busiest_slots':
            return [
                'title'      => 'Busiest Time Slots & Weekdays',
                'columns'    => ['weekday' => 'Weekday', 'time_slot' => 'Time Slot', 'shows_count' => 'Shows', 'tickets_sold' => 'Tickets', 'revenue' => 'Revenue (₹)'],
                'money_cols' => ['revenue'],
                'sql'        => "SELECT DAYNAME(s.show_time) AS weekday,
                                        CONCAT(LPAD(HOUR(s.show_time), 2, '0'), ':00') AS time_slot,
                                        COUNT(DISTINCT s.id) AS shows_count,
                                        COUNT(bs.id) AS tickets_sold,
                                        COALESCE(SUM(bs.price), 0) AS revenue
                                 FROM shows s
                                 INNER JOIN bookings b ON b.show_id = s.id AND $statusFilter
                                 LEFT JOIN booking_seats bs ON $seatJoinFilter
                                 WHERE 1=1 $dateWhereS
                                 GROUP BY DAYOFWEEK(s.show_time), weekday, time_slot
                                 ORDER BY tickets_sold DESC, revenue DESC",
                'params'     => $dateParamsS,
            ];

        case 'top_customers':
            return [
                'title'      => 'Top Customers',
                'columns'    => ['name' => 'Customer', 'email' => 'Email', 'bookings_count' => 'Bookings', 'tickets_bought' => 'Tickets', 'total_spent' => 'Total Spent (₹)'],
                'money_cols' => ['total_spent'],
                'sql'        => "SELECT u.name, u.email,
                                        COUNT(DISTINCT b.id) AS bookings_count,
                                        COUNT(bs.id) AS tickets_bought,
                                        COALESCE(SUM(bs.price), 0) AS total_spent
                                 FROM users u
                                 INNER JOIN bookings b ON b.user_id = u.id AND $statusFilter $dateWhereB
                                 LEFT JOIN booking_seats bs ON $seatJoinFilter
                                 GROUP BY u.id, u.name, u.email
                                 ORDER BY total_spent DESC, bookings_count DESC",
                'params'     => $dateParamsB,
            ];

        case 'cancellations':
            $cWhere = '';
            $cParams = [];
            if ($from !== '') {
                $cWhere .= ' AND b.cancelled_at >= ?';
                $cParams[] = $from . ' 00:00:00';
            }
            if ($to !== '') {
                $cWhere .= ' AND b.cancelled_at <= ?';
                $cParams[] = $to . ' 23:59:59';
            }
            return [
                'title'      => 'Cancellations',
                'columns'    => ['booking_code' => 'Code', 'customer_name' => 'Customer', 'movie_title' => 'Movie', 'cancelled_at' => 'Cancelled At', 'cancelled_by' => 'Cancelled By', 'refund_value' => 'Refund Value (₹)'],
                'money_cols' => ['refund_value'],
                'sql'        => "SELECT b.booking_code, u.name AS customer_name, m.title AS movie_title,
                                        b.cancelled_at, COALESCE(cb.name, 'System') AS cancelled_by,
                                        b.total_amount AS refund_value
                                 FROM bookings b
                                 INNER JOIN users u ON u.id = b.user_id
                                 INNER JOIN shows s ON s.id = b.show_id
                                 INNER JOIN movies m ON m.id = s.movie_id
                                 LEFT JOIN users cb ON cb.id = b.cancelled_by
                                 WHERE b.status = 'cancelled' $cWhere
                                 ORDER BY b.cancelled_at DESC, b.id DESC",
                'params'     => $cParams,
            ];

        case 'screen_util':
            return [
                'title'      => 'Screen Utilisation',
                'columns'    => ['name' => 'Screen', 'capacity' => 'Seats/Show', 'shows_count' => 'Shows', 'tickets_sold' => 'Tickets Sold', 'util_pct' => 'Utilisation %', 'revenue' => 'Revenue (₹)'],
                'money_cols' => ['revenue'],
                'sql'        => "SELECT sc.name,
                                        (sc.total_rows * sc.seats_per_row) AS capacity,
                                        COUNT(DISTINCT s.id) AS shows_count,
                                        COUNT(bs.id) AS tickets_sold,
                                        ROUND((COUNT(bs.id) * 100.0) / GREATEST(COUNT(DISTINCT s.id) * sc.total_rows * sc.seats_per_row, 1), 1) AS util_pct,
                                        COALESCE(SUM(bs.price), 0) AS revenue
                                 FROM screens sc
                                 LEFT JOIN shows s ON s.screen_id = sc.id $dateWhereS
                                 LEFT JOIN bookings b ON b.show_id = s.id AND $statusFilter
                                 LEFT JOIN booking_seats bs ON $seatJoinFilter
                                 GROUP BY sc.id, sc.name, sc.total_rows, sc.seats_per_row
                                 ORDER BY util_pct DESC, revenue DESC",
                'params'     => $dateParamsS,
            ];

        case 'inactive_users':
            return [
                'title'      => "Inactive Users (no booking in last $inactiveDays days)",
                'columns'    => ['name' => 'Name', 'email' => 'Email', 'created_at' => 'Joined', 'last_booking' => 'Last Confirmed Booking'],
                'money_cols' => [],
                'sql'        => "SELECT u.name, u.email, u.created_at,
                                        MAX(CASE WHEN b.status = 'confirmed' THEN b.created_at END) AS last_booking
                                 FROM users u
                                 LEFT JOIN bookings b ON b.user_id = u.id
                                 WHERE u.role = 'user'
                                 GROUP BY u.id, u.name, u.email, u.created_at
                                 HAVING last_booking IS NULL OR last_booking < DATE_SUB(NOW(), INTERVAL ? DAY)
                                 ORDER BY u.created_at DESC",
                'params'     => [$inactiveDays],
            ];

        default:
            throw new QueryBuilderException('Invalid report selected.');
    }
}
