<?php
// This migration adds an "end_date" column to the subscriptions table: the
// last day a subscription runs. It is disabled once that day has passed, and
// no payment after it is shown or notified.

$columnQuery = $db->query("SELECT * FROM pragma_table_info('subscriptions') where name='end_date'");
$columnRequired = $columnQuery->fetchArray(SQLITE3_ASSOC) === false;

if ($columnRequired) {
    $db->exec('ALTER TABLE subscriptions ADD COLUMN end_date DATE;');
}

?>
