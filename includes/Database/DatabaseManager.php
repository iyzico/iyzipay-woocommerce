<?php

namespace Iyzico\IyzipayWoocommerce\Database;

defined('ABSPATH') || exit;

use Exception;
use Iyzico\IyzipayWoocommerce\Common\Helpers\Logger;

class DatabaseManager
{
    // Columns a row update may write; order_id and token identify the row and never change.
    private const UPDATABLE_COLUMNS = ['status', 'payment_status', 'payment_id', 'conversation_id', 'total_amount'];

    // Highest iyzico_order_id written by 3.5.x (see recordLegacyRowCeiling()).
    public const LEGACY_ROW_CEILING_OPTION = 'iyzico_legacy_row_ceiling';

    // Target definitions updateTables() enforces with MODIFY.
    private const MODIFIED_COLUMNS = [
        'payment_id' => 'varchar(50)',
        'conversation_id' => 'varchar(50)',
        'token' => 'varchar(100)',
    ];

    private static $wpdb;
    private static $logger;

    public static function init($wpdb, Logger $logger): void
    {
        self::$wpdb = $wpdb;
        self::$logger = $logger;
    }

    /**
     * The legacy wp_iyzico_card table (saved-card feature, never functional) is no longer
     * created; existing copies are left alone and removed only by uninstall.php.
     *
     * @return bool true when the iyzico order table exists afterwards.
     */
    public static function createTables(): bool
    {
        self::ensureInitialized();
        try {
            require_once(ABSPATH.'wp-admin/includes/upgrade.php');

            global $wpdb;
            $table_name = $wpdb->prefix.'iyzico_order';
            $charset_collate = $wpdb->get_charset_collate();

            // dbDelta adds missing columns/indexes to existing tables as well.
            $sql = "CREATE TABLE $table_name (
                iyzico_order_id int(11) NOT NULL AUTO_INCREMENT,
                payment_id varchar(50) NULL,
                order_id int(11) NOT NULL,
                total_amount decimal(10,2),
                status varchar(20),
                conversation_id varchar(50) NULL,
                token varchar(100) NULL,
                payment_status varchar(50) NULL,
                created_at timestamp DEFAULT current_timestamp,
                PRIMARY KEY  (iyzico_order_id),
                KEY order_id (order_id),
                KEY token (token),
                KEY payment_id (payment_id)
            ) $charset_collate;";
            dbDelta($sql);

            // dbDelta reports no errors, so success is judged by the result.
            if (!self::tableExists($table_name)) {
                self::$logger->error('Error creating tables: iyzico order table missing after dbDelta. '.$wpdb->last_error);

                return false;
            }

            self::$logger->info('Tables created successfully');

            self::recordLegacyRowCeiling();

            return true;
        } catch (Exception $e) {
            self::$logger->error('Error creating tables: '.$e->getMessage());

            return false;
        }
    }

    private static function ensureInitialized(): void
    {
        if (!isset(self::$wpdb) || self::$wpdb === null) {
            global $wpdb;
            self::$wpdb = $wpdb;
        }
        if (!isset(self::$logger)) {
            self::$logger = new Logger();
        }
    }

    /**
     * Idempotent: every ADD/MODIFY runs only when SHOW COLUMNS shows the column
     * missing or not yet at its target definition, so repeated runs issue no ALTER.
     *
     * @return bool true when the table exists and every needed ALTER succeeded.
     */
    public static function updateTables(): bool
    {
        self::ensureInitialized();
        try {
            global $wpdb;
            $table_name = $wpdb->prefix.'iyzico_order';

            if (!self::tableExists($table_name)) {
                self::$logger->error('iyzico_order table does not exist');

                return false;
            }

            $success = true;

            if (!self::getColumn($table_name, 'conversation_id')) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $success = $wpdb->query("ALTER TABLE {$table_name} ADD conversation_id VARCHAR(50) NULL AFTER status") !== false && $success;
            }

            if (!self::getColumn($table_name, 'token')) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $success = $wpdb->query("ALTER TABLE {$table_name} ADD token VARCHAR(100) NULL AFTER conversation_id") !== false && $success;
            }

            if (!self::getColumn($table_name, 'payment_status')) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $success = $wpdb->query("ALTER TABLE {$table_name} ADD payment_status VARCHAR(50) NULL AFTER token") !== false && $success;
            }

            foreach (self::MODIFIED_COLUMNS as $column => $type) {
                $current = self::getColumn($table_name, $column);

                if (!$current) {
                    self::$logger->error('iyzico_order column missing: '.$column);
                    $success = false;
                    continue;
                }

                if (strtolower((string) $current->Type) === $type && strtoupper((string) $current->Null) === 'YES') {
                    continue;
                }

                // $type is a column type from the MODIFIED_COLUMNS constant, never user input.
                // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
                $success = $wpdb->query($wpdb->prepare('ALTER TABLE %i MODIFY %i '.strtoupper($type).' NULL', $table_name, $column)) !== false && $success;
                // phpcs:enable
            }

            if (!$success) {
                self::$logger->error('Error updating tables: '.$wpdb->last_error);

                return false;
            }

            self::$logger->info('Table columns verified and updated successfully');

            return true;
        } catch (Exception $e) {
            self::$logger->error('Error updating tables: '.$e->getMessage());

            return false;
        }
    }

    private static function tableExists(string $tableName): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return !empty($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($tableName))));
    }

    /**
     * @return object|null SHOW COLUMNS row (Field, Type, Null, ...) or null when the column is missing.
     */
    private static function getColumn(string $tableName, string $column)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $row = $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM {$tableName} LIKE %s", $wpdb->esc_like($column)));

        return is_object($row) ? $row : null;
    }

    public static function createOrder(
        $paymentId,
        $orderId,
        $totalAmount,
        $status,
        $conversationId,
        $token,
        $paymentStatus
    ) {
        self::ensureInitialized();
        $tableName = self::$wpdb->prefix.'iyzico_order';

        self::recordLegacyRowCeiling();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        return self::$wpdb->insert(
            $tableName,
            [
                'payment_id' => $paymentId,
                'order_id' => $orderId,
                'total_amount' => $totalAmount,
                'status' => $status,
                'conversation_id' => $conversationId,
                'token' => $token,
                'payment_status' => $paymentStatus
            ],
            ['%s', '%d', '%f', '%s', '%s', '%s', '%s']
        );
    }

    /**
     * One row per checkout token: a token already in the table updates its own
     * row (see updateRow(): empty values are ignored, payment_id and
     * total_amount are write-once), a new token inserts a new row, so an
     * earlier token of the same order stays resolvable and a settled payment
     * ID is never overwritten by a later initialize.
     *
     * total_amount written at initialize is the order total and is the
     * reference amount for settle-time reconciliation.
     *
     * @return bool true when the row was written.
     */
    public static function createOrUpdateOrder(
        $paymentId,
        $orderId,
        $conversationId,
        $token,
        $totalAmount,
        $status,
        $paymentStatus
    ) {
        try {
            self::ensureInitialized();
            $tableName = self::$wpdb->prefix.'iyzico_order';
            $token = is_scalar($token) ? (string) $token : '';

            // A row without a token is never matched by a callback or webhook, and a
            // failed initialize must not leave one behind.
            if ($token === '' || (int) $orderId <= 0) {
                self::$logger->warn('createOrUpdateOrder: no row written for order '.$orderId.' (missing token or order ID)');

                return false;
            }

            $existingOrder = self::findOrderByToken($token);
            if (is_array($existingOrder)) {
                return self::updateRow((int) $existingOrder['iyzico_order_id'], [
                    'payment_id' => $paymentId,
                    'conversation_id' => $conversationId,
                    'total_amount' => $totalAmount,
                    'status' => $status,
                    'payment_status' => $paymentStatus
                ]);
            }

            // Before this version's first row, so the rows 3.5.x wrote stay recognizable.
            self::recordLegacyRowCeiling();

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $inserted = self::$wpdb->insert(
                $tableName,
                [
                    'payment_id' => is_scalar($paymentId) && (string) $paymentId !== '' ? (string) $paymentId : null,
                    'order_id' => (int) $orderId,
                    'conversation_id' => $conversationId,
                    'token' => $token,
                    'total_amount' => is_numeric($totalAmount) ? round((float) $totalAmount, 2) : null,
                    'status' => $status,
                    'payment_status' => $paymentStatus
                ],
                ['%s', '%d', '%s', '%s', '%f', '%s', '%s']
            );

            return $inserted !== false;
        } catch (Exception $e) {
            self::$logger->error('Error in createOrUpdateOrder: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Updates the row of one checkout token (the latest row if a legacy table
     * holds the token twice). Use this instead of the *ByOrderId writers.
     *
     * Allowed keys: status, payment_status, payment_id, conversation_id,
     * total_amount; other keys are ignored and logged. Null/empty values are
     * skipped, so nothing is ever cleared. payment_id and total_amount are
     * write-once: they are only set while the row's value is empty (NULL/''
     * resp. NULL/0), so a settled payment ID and the initialize-time reference
     * amount are never replaced.
     *
     * @param string $token
     * @param array  $data column => value
     *
     * @return bool false when the token is empty, has no row, or the query failed.
     */
    public static function updateByToken($token, array $data): bool
    {
        try {
            self::ensureInitialized();
            $token = is_scalar($token) ? (string) $token : '';

            if ($token === '') {
                return false;
            }

            $row = self::findOrderByToken($token);
            if (!is_array($row)) {
                return false;
            }

            return self::updateRow((int) $row['iyzico_order_id'], $data);
        } catch (Exception $e) {
            self::$logger->error('Error in updateByToken: '.$e->getMessage());

            return false;
        }
    }

    private static function updateRow(int $rowId, array $data): bool
    {
        $tableName = self::$wpdb->prefix.'iyzico_order';
        $assignments = [];
        $values = [];

        foreach ($data as $column => $value) {
            if (!in_array($column, self::UPDATABLE_COLUMNS, true)) {
                self::$logger->warn('DatabaseManager: ignored write to column '.$column);
                continue;
            }

            // A missing value (e.g. a failed retrieve) never clears what was recorded.
            if (!is_scalar($value) || (string) $value === '') {
                continue;
            }

            if ($column === 'total_amount') {
                if (!is_numeric($value)) {
                    continue;
                }
                $assignments[] = 'total_amount = CASE WHEN total_amount IS NULL OR total_amount = 0 THEN %f ELSE total_amount END';
                $values[] = round((float) $value, 2);
            } elseif ($column === 'payment_id') {
                // Conditional in SQL so two concurrent settles cannot both win.
                $assignments[] = "payment_id = CASE WHEN payment_id IS NULL OR payment_id = '' THEN %s ELSE payment_id END";
                $values[] = (string) $value;
            } else {
                $assignments[] = '%i = %s';
                $values[] = $column;
                $values[] = (string) $value;
            }
        }

        if (empty($assignments)) {
            return true;
        }

        array_unshift($values, $tableName);
        $values[] = $rowId;

        // $assignments holds only fixed placeholder fragments; every column name and value is bound.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        $result = self::$wpdb->query(self::$wpdb->prepare(
            'UPDATE %i SET '.implode(', ', $assignments).' WHERE iyzico_order_id = %d',
            $values
        ));
        // phpcs:enable

        return $result !== false;
    }

    /**
     * Legacy order-keyed writes go to the order's latest row only, never to
     * every token row of the order.
     */
    private static function updateLatestRowByOrderId($orderId, array $data): bool
    {
        try {
            self::ensureInitialized();
            $row = self::findOrderByOrderId($orderId);

            if (!is_array($row)) {
                return false;
            }

            return self::updateRow((int) $row['iyzico_order_id'], $data);
        } catch (Exception $e) {
            self::$logger->error('Error in updateLatestRowByOrderId: '.$e->getMessage());

            return false;
        }
    }

    public static function findOrderByOrderId($orderId)
    {
        self::ensureInitialized();
        $tableName = self::$wpdb->prefix.'iyzico_order';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = self::$wpdb->prepare("
			SELECT *
			FROM %i
			WHERE order_id = %d
			ORDER BY iyzico_order_id DESC LIMIT 1;
		", $tableName, $orderId);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
        return self::$wpdb->get_row($sql, ARRAY_A);
    }

    /**
     * @deprecated Writes only the order's latest row; with one row per token that may be another token's row. Use updateByToken().
     */
    public static function updateStatusByOrderId($orderId, $status)
    {
        return self::updateLatestRowByOrderId($orderId, ['status' => $status]);
    }

    /**
     * @deprecated Writes only the order's latest row; with one row per token that may be another token's row. Use updateByToken().
     */
    public static function updatePaymentStatusByOrderId($orderId, $paymentStatus)
    {
        return self::updateLatestRowByOrderId($orderId, ['payment_status' => $paymentStatus]);
    }

    /**
     * @deprecated Writes only the order's latest row and never replaces a non-empty payment_id. Use updateByToken().
     */
    public static function updatePaymentIdByOrderId($orderId, $paymentId)
    {
        return self::updateLatestRowByOrderId($orderId, ['payment_id' => $paymentId]);
    }

    /**
     * @deprecated Writes only the order's latest row and only while its total_amount is empty. Use updateByToken().
     */
    public static function updateTotalAmountByOrderId($orderId, $totalAmount)
    {
        return self::updateLatestRowByOrderId($orderId, ['total_amount' => $totalAmount]);
    }

    /**
     * Row holding the iyzico payment to refund: the row whose payment_id equals
     * $paymentId when given and present, else the order's latest row with a
     * non-empty payment_id, else null.
     */
    public static function findPaymentRowForRefund(int $orderId, string $paymentId = ''): ?array
    {
        self::ensureInitialized();
        $tableName = self::$wpdb->prefix.'iyzico_order';

        if ($paymentId !== '') {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $sql = self::$wpdb->prepare("
                SELECT *
                FROM %i
                WHERE order_id = %d AND payment_id = %s
                ORDER BY iyzico_order_id DESC LIMIT 1;
            ", $tableName, $orderId, $paymentId);

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
            $row = self::$wpdb->get_row($sql, ARRAY_A);

            if (is_array($row)) {
                return $row;
            }
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = self::$wpdb->prepare("
            SELECT *
            FROM %i
            WHERE order_id = %d AND payment_id IS NOT NULL AND payment_id <> ''
            ORDER BY iyzico_order_id DESC LIMIT 1;
        ", $tableName, $orderId);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
        $row = self::$wpdb->get_row($sql, ARRAY_A);

        return is_array($row) ? $row : null;
    }

    public static function findOrderByToken($token)
    {
        self::ensureInitialized();
        $tableName = self::$wpdb->prefix.'iyzico_order';

        if (!is_scalar($token) || (string) $token === '') {
            return null;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = self::$wpdb->prepare("
			SELECT *
			FROM %i
			WHERE token = %s
			ORDER BY iyzico_order_id DESC LIMIT 1;
		", $tableName, $token);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
        $row = self::$wpdb->get_row($sql, ARRAY_A);

        // The table's collation compares case- and accent-insensitively and ignores trailing spaces:
        // only the exact token iyzico issued matches, so a variant of a known token is unknown.
        if (!is_array($row) || !hash_equals((string) ($row['token'] ?? ''), (string) $token)) {
            return null;
        }

        return $row;
    }

    /**
     * Whether the row was written by 3.5.x, which sent the catalog basket sum as price (before
     * coupons, without tax on tax-exclusive stores) while keeping the order total as total_amount.
     * Such rows are recognized by their ID: see recordLegacyRowCeiling().
     */
    public static function isLegacyRow(array $row): bool
    {
        $rowId = (int) ($row['iyzico_order_id'] ?? 0);

        if ($rowId <= 0) {
            return false;
        }

        self::recordLegacyRowCeiling();

        return $rowId <= (int) get_option(self::LEGACY_ROW_CEILING_OPTION, 0);
    }

    /**
     * Records, once, the highest row ID written before this version wrote its first row: every
     * row up to it is a 3.5.x row. Runs on the database update and before every row insert. The
     * maximum is read by the INSERT itself and INSERT IGNORE keeps the first value, so a
     * concurrent insert can never raise it past a row this version wrote. 0 on a new install.
     */
    public static function recordLegacyRowCeiling(): void
    {
        self::ensureInitialized();

        $tableName = self::$wpdb->prefix.'iyzico_order';
        $ceiling = get_option(self::LEGACY_ROW_CEILING_OPTION, false);

        if ($ceiling !== false) {
            self::lowerStaleLegacyRowCeiling($tableName, (int) $ceiling);

            return;
        }

        if (!self::tableExists($tableName)) {
            return;
        }

        $wpdb = self::$wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (option_name, option_value, autoload) SELECT %s, COALESCE(MAX(iyzico_order_id), 0), 'yes' FROM %i",
            $wpdb->options,
            self::LEGACY_ROW_CEILING_OPTION,
            $tableName
        ));

        if ($inserted === false) {
            self::$logger->error('DatabaseManager: legacy row ceiling could not be recorded: '.self::$wpdb->last_error);
        }

        // get_option() may have cached the option as missing.
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete(self::LEGACY_ROW_CEILING_OPTION, 'options');
    }

    /**
     * The ceiling belongs to the table it was read from, but the option outlives it: 3.5.x drops
     * the table on deactivation and keeps the option. A table created again numbers its rows anew,
     * so a ceiling above its highest row ID would mark this version's first rows as 3.5.x rows; it
     * is lowered to that ID before this version writes into the new table (every insert and the
     * table update run this first). Rows 3.5.x wrote above a ceiling it never knew about cannot be
     * told apart by ID: they get the strict price check.
     */
    private static function lowerStaleLegacyRowCeiling(string $tableName, int $ceiling): void
    {
        if ($ceiling <= 0) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $maxRowId = self::$wpdb->get_var("SELECT COALESCE(MAX(iyzico_order_id), 0) FROM {$tableName}");

        // null: the table is missing or the query failed, so nothing is known about it.
        if ($maxRowId === null || !is_numeric($maxRowId) || (int) $maxRowId >= $ceiling) {
            return;
        }

        self::$logger->warn('DatabaseManager: legacy row ceiling '.$ceiling.' is above the highest iyzico order row '.(int) $maxRowId.' (table created again); lowered.');
        update_option(self::LEGACY_ROW_CEILING_OPTION, (string) (int) $maxRowId, true);
    }
}
