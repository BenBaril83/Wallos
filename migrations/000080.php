<?php
// This migration adds an "end_date_notify_days" column to the subscriptions
// table: how many days before its end date to send a reminder that the
// subscription is ending. NULL sends none, 0 sends it on the end date.

$columnQuery = $db->query("SELECT * FROM pragma_table_info('subscriptions') where name='end_date_notify_days'");
$columnRequired = $columnQuery->fetchArray(SQLITE3_ASSOC) === false;

if ($columnRequired) {
    $db->exec('ALTER TABLE subscriptions ADD COLUMN end_date_notify_days INTEGER;');
}

?>
