<?php
require_once __DIR__ . '/api_folders_actions_test.php';
require_once WALLOS_ROOT . '/includes/payment_schedule.php';
require_once WALLOS_ROOT . '/includes/budget_period_calculations.php';
require_once WALLOS_ROOT . '/includes/upcoming_payments.php';
require_once WALLOS_ROOT . '/includes/user_data_transfer.php';

wallos_test('end date: the migration adds the column once', function () {
    $db = wallos_test_open_database();
    assert_true($db->querySingle("SELECT COUNT(*) FROM pragma_table_info('subscriptions') WHERE name = 'end_date'") === 1, 'column exists');
    include WALLOS_ROOT . '/migrations/000079.php';
    assert_true($db->querySingle("SELECT COUNT(*) FROM pragma_table_info('subscriptions') WHERE name = 'end_date'") === 1, 'running it again changes nothing');
});

wallos_test('end date: helpers tell a payment after the end, and an ended subscription', function () {
    $today = new DateTime('2027-03-10');
    assert_same(null, wallos_end_date(''), 'empty is none');
    assert_same(null, wallos_end_date('2027-02-30'), 'not a date is none');
    assert_same('2027-03-10', wallos_end_date('2027-03-10'), 'a date is kept');

    assert_same(false, wallos_after_end_date('2027-04-01', null), 'no end date, nothing is after it');
    assert_same(false, wallos_after_end_date('2027-03-10', '2027-03-10'), 'a payment on the end date is made');
    assert_same(true, wallos_after_end_date(new DateTime('2027-03-11'), '2027-03-10'), 'the day after is not');

    assert_same(false, wallos_subscription_ended(null, $today), 'no end date never ends');
    assert_same(false, wallos_subscription_ended('2027-03-10', $today), 'still runs on its last day');
    assert_same(true, wallos_subscription_ended('2027-03-09', $today), 'over the day after');
});

wallos_test('end date: the payment cron disables subscriptions past their end date', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $eur = wallos_test_currency_id(1, 0);
    $db->exec("INSERT INTO subscriptions (id, user_id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, inactive, end_date) VALUES
        (1, 1, 'Ended',    1, $eur, '2027-03-01', 3, 1, 1, 0, '2027-03-09'),
        (2, 1, 'Last day', 1, $eur, '2027-03-01', 3, 1, 1, 0, '2027-03-10'),
        (3, 1, 'Open',     1, $eur, '2027-03-01', 3, 1, 1, 0, NULL),
        (4, 1, 'Manual',   1, $eur, '2027-01-01', 3, 1, 0, 0, '2027-02-01')");

    $source = file_get_contents(WALLOS_ROOT . '/endpoints/cronjobs/updatenextpayment.php');
    $start = strpos($source, '$query = "SELECT id, next_payment');
    $end = strpos($source, 'echo "Updated next payment dates"');
    $currentDate = new DateTime('2027-03-10');
    $currentDateString = $currentDate->format('Y-m-d');
    ob_start();
    eval(substr($source, $start, $end - $start));
    ob_end_clean();

    $inactive = fn($id) => $db->querySingle("SELECT inactive FROM subscriptions WHERE id = $id");
    assert_same(1, $inactive(1), 'disabled the day after its end date');
    assert_same(0, $inactive(2), 'still active on its last day');
    assert_same(0, $inactive(3), 'no end date, untouched');
    assert_same(1, $inactive(4), 'manual renewals end too');
    $db->close();
});

wallos_test('end date: no occurrence is projected after it', function () {
    $subscription = ['next_payment' => '2027-01-15', 'cycle' => 3, 'frequency' => 1, 'auto_renew' => 1, 'end_date' => '2027-03-20'];
    $dates = fn($s) => array_map(fn($d) => $d->format('Y-m-d'),
        getSubscriptionOccurrencesInRange($s, new DateTime('2027-01-01'), new DateTime('2027-06-30')));

    assert_same(['2027-01-15', '2027-02-15', '2027-03-15'], $dates($subscription), 'stops at the end date');
    assert_same(['2027-01-15', '2027-02-15', '2027-03-15', '2027-04-15', '2027-05-15', '2027-06-15'],
        $dates(['end_date' => null] + $subscription), 'without one, it goes on');
    assert_same([], $dates(['next_payment' => '2027-04-01', 'auto_renew' => 0] + $subscription), 'a manual payment after it is not counted');
});

wallos_test('end date: the dashboard leaves out a next payment after it', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    $eur = wallos_test_currency_id(1, 0);
    $next = (new DateTime('today'))->modify('+10 days')->format('Y-m-d');
    $before = (new DateTime('today'))->modify('+5 days')->format('Y-m-d');
    $db->exec("INSERT INTO subscriptions (user_id, name, price, currency_id, next_payment, cycle, frequency, inactive, end_date) VALUES
        (1, 'Ends first', 1, $eur, '$next', 3, 1, 0, '$before'),
        (1, 'Ends on it', 1, $eur, '$next', 3, 1, 0, '$next')");

    assert_same(['Ends on it'], array_column(get_upcoming_payments($db, 1, 3), 'name'), 'only the payment that will be made');
});

wallos_test('end date: the API validates it, saves it and disables an ended subscription', function () {
    [$file, $db] = wallos_api_fixture();
    $endDate = fn($id) => $db->querySingle("SELECT end_date FROM subscriptions WHERE id = $id");
    $inactive = fn($id) => $db->querySingle("SELECT inactive FROM subscriptions WHERE id = $id");
    $future = (new DateTime('today'))->modify('+1 year')->format('Y-m-d');

    $id = wallos_api_add_subscription($file, ['start_date' => '2020-01-01', 'end_date' => $future]);
    assert_true(is_int($id), 'added');
    assert_same($future, $endDate($id), 'saved on add');
    assert_same(0, $inactive($id), 'still running');

    $edit = ['api_key' => 'key-alice', 'action' => 'edit', 'id' => $id];
    wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['price' => '11']);
    assert_same($future, $endDate($id), 'kept through an unrelated edit');

    $refused = wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['end_date' => '2019-12-31']);
    assert_same(false, $refused['success'] ?? null, 'before the start date is refused');
    $refused = wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['end_date' => 'soon']);
    assert_same(false, $refused['success'] ?? null, 'not a date is refused');
    assert_same($future, $endDate($id), 'nothing changed');

    wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['end_date' => '2021-06-30']);
    assert_same('2021-06-30', $endDate($id), 'a past end date is saved');
    assert_same(1, $inactive($id), 'and the subscription is over');

    wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['end_date' => '', 'inactive' => '0']);
    assert_same(null, $endDate($id), 'cleared');
    assert_same(0, $inactive($id), 'and it can run again');

    $oneTime = wallos_api_add_subscription($file, ['cycle' => '5', 'end_date' => $future]);
    assert_same(null, $endDate($oneTime), 'a one-time payment has no end date');
});

wallos_test('end date: clone, data export and import keep it', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    wallos_test_create_user($db, 2, 'bob');
    $eur = wallos_test_currency_id(1, 0);
    $db->exec("INSERT INTO subscriptions (id, user_id, name, price, currency_id, next_payment, cycle, frequency, end_date)
        VALUES (700, 1, 'Contract', 9, $eur, '2027-02-01', 3, 1, '2027-12-31')");

    require_once WALLOS_ROOT . '/includes/subscription_actions.php';
    $copy = wallos_clone_subscription($db, 1, 700);
    assert_same('2027-12-31', $db->querySingle("SELECT end_date FROM subscriptions WHERE id = " . (int) $copy), 'cloned');
    $db->exec("DELETE FROM subscriptions WHERE id = " . (int) $copy);

    $dir = WALLOS_TEST_TMP . '/end-date-' . uniqid('', true);
    mkdir($dir, 0700, true);
    $export = wallos_export_user_data($db, 1, $dir);
    assert_same('2027-12-31', $export['subscriptions'][0]['end_date'] ?? null, 'exported');

    wallos_import_user_data($db, 2, json_encode($export), $dir);
    assert_same('2027-12-31', $db->querySingle("SELECT end_date FROM subscriptions WHERE user_id = 2 AND name = 'Contract'"), 'imported');
});
