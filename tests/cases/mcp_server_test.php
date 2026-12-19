<?php
require_once __DIR__ . '/api_bridge_test.php';

/** Sends one JSON-RPC request to the MCP server, as bob unless told otherwise. */
function wallos_mcp_call($method, array $params = [], array $options = [])
{
    $message = ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method] + ($params ? ['params' => $params] : []);

    return wallos_http_call('api/mcp/' . ($options['query'] ?? ''), ['json' => $message] + $options + ['key' => 'key-bob']);
}

/** Calls a tool and gives [the endpoint's answer, whether it is flagged as an error]. */
function wallos_mcp_tool($name, array $arguments = [], array $options = [])
{
    [$response] = wallos_mcp_call('tools/call', ['name' => $name, 'arguments' => (object) $arguments], $options);
    $result = $response['result'] ?? [];

    return [json_decode($result['content'][0]['text'] ?? '', true), $result['isError'] ?? null];
}

wallos_test('MCP: needs a valid API key, from a header or the query', function () {
    [$response, $headers, $status] = wallos_mcp_call('ping', [], ['key' => null]);
    assert_same(401, $status, 'no key is refused');
    assert_same(-32001, $response['error']['code'] ?? null, 'with a JSON-RPC error');
    assert_contains('WWW-Authenticate: Bearer', $headers, 'and says how to authenticate');

    assert_same(401, wallos_mcp_call('ping', [], ['key' => 'wrong'])[2], 'a wrong key is refused');
    assert_same(200, wallos_mcp_call('ping', [], ['key' => null, 'headers' => ['Authorization: Bearer key-bob']])[2], 'a bearer token works');
    [$response, $headers, $status] = wallos_mcp_call('ping', [], ['key' => null, 'query' => '?api_key=key-bob']);
    assert_same(200, $status, 'a key in the query works');
    assert_true(isset($response['result']), 'ping answers');
    assert_same(0, preg_match('/^Set-Cookie:/mi', $headers), 'no session cookie');
});

wallos_test('MCP: speaks the protocol over Streamable HTTP', function () {
    [$response] = wallos_mcp_call('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']]);
    assert_same('2025-06-18', $response['result']['protocolVersion'] ?? null, 'a supported version is kept');
    assert_true(isset($response['result']['capabilities']['tools']), 'offers tools');
    assert_same('wallos', $response['result']['serverInfo']['name'] ?? null, 'names itself');

    [$response] = wallos_mcp_call('initialize', ['protocolVersion' => '1999-01-01']);
    assert_same('2025-11-25', $response['result']['protocolVersion'] ?? null, 'an unknown version gets the latest');

    [$response] = wallos_mcp_call('tools/list');
    $tools = array_column($response['result']['tools'] ?? [], null, 'name');
    foreach (['list_subscriptions', 'get_subscription', 'add_subscription', 'edit_subscription', 'delete_subscription', 'list_currencies'] as $name) {
        assert_true(isset($tools[$name]['inputSchema']['type']), "$name is listed with a schema");
    }
    assert_same(false, isset($tools['add_subscription']['endpoint']), 'the endpoint behind a tool is not shown');
    assert_same(true, $tools['delete_subscription']['annotations']['destructiveHint'] ?? null, 'deleting is marked destructive');

    [$body, , $status] = wallos_http_call('api/mcp/', ['json' => ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], 'key' => 'key-bob']);
    assert_same([202, null], [$status, $body], 'a notification gets 202 and no body');

    assert_same(405, wallos_http_call('api/mcp/', ['key' => 'key-bob'])[2], 'GET is refused');
    assert_same(-32601, wallos_mcp_call('resources/list')[0]['error']['code'] ?? null, 'an unknown method is refused');
    assert_same(-32602, wallos_mcp_call('tools/call', ['name' => 'drop_tables'])[0]['error']['code'] ?? null, 'an unknown tool is refused');
    assert_same(400, wallos_mcp_call('ping', [], ['headers' => ['MCP-Protocol-Version: 1999-01-01']])[2], 'an unsupported protocol header is refused');
    assert_same(400, wallos_http_call('api/mcp/', ['json' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']], 'key' => 'key-bob'])[2], 'a batch is refused');
});

wallos_test('MCP: tools add, view, edit and delete subscriptions of the key\'s account only', function () {
    $db = wallos_http_app()['db'];
    $currency = wallos_test_currency_id(2, 0);

    [$currencies] = wallos_mcp_tool('list_currencies');
    assert_true(in_array($currency, array_column($currencies['currencies'] ?? [], 'id')), 'lists the currencies to choose from');

    [$added, $isError] = wallos_mcp_tool('add_subscription', [
        'name' => 'Music', 'price' => 9.99, 'currency_id' => $currency, 'cycle' => 3, 'frequency' => 1,
        'next_payment' => '2030-01-15', 'notify' => true, 'notify_days_before' => 3,
    ]);
    assert_same(false, $isError, 'added');
    $id = $added['subscriptionId'] ?? 0;
    $row = $db->querySingle("SELECT name, price, user_id, notify, notify_days_before FROM subscriptions WHERE id = $id", true);
    assert_same(['name' => 'Music', 'price' => 9.99, 'user_id' => 2, 'notify' => 1, 'notify_days_before' => 3], $row, 'stored for bob as given');

    [$subscription] = wallos_mcp_tool('get_subscription', ['id' => $id]);
    assert_same('Music', $subscription['subscription']['name'] ?? null, 'can be read back');

    [, $isError] = wallos_mcp_tool('edit_subscription', ['id' => $id, 'price' => 12, 'notify_days_before' => null]);
    assert_same(false, $isError, 'edited');
    $row = $db->querySingle("SELECT name, price, notify_days_before FROM subscriptions WHERE id = $id", true);
    assert_same(['name' => 'Music', 'price' => 12.0, 'notify_days_before' => null], $row, 'only the given fields change, and null clears');

    [$list] = wallos_mcp_tool('list_subscriptions', ['state' => 0]);
    assert_same([$id], array_column($list['subscriptions'] ?? [], 'id'), 'listed');
    [$list] = wallos_mcp_tool('list_subscriptions', ['category' => [], 'member' => [], 'payment' => []]);
    assert_same([$id], array_column($list['subscriptions'] ?? [], 'id'), 'empty filters filter nothing');
    [$list] = wallos_mcp_tool('list_subscriptions', [], ['key' => 'key-admin']);
    assert_same([], $list['subscriptions'] ?? null, 'not listed for another account');

    [$response, $isError] = wallos_mcp_tool('delete_subscription', ['id' => $id], ['key' => 'key-admin']);
    assert_same([false, true], [$response['success'] ?? null, $isError], 'another account cannot delete it');

    [, $isError] = wallos_mcp_tool('delete_subscription', ['id' => $id]);
    assert_same(false, $isError, 'deleted');
    assert_same(0, $db->querySingle("SELECT COUNT(*) FROM subscriptions WHERE id = $id"), 'gone');
});

wallos_test('MCP: arguments that do not fit are refused before the endpoint runs', function () {
    $db = wallos_http_app()['db'];
    $before = $db->querySingle('SELECT COUNT(*) FROM subscriptions');
    $valid = ['name' => 'X', 'price' => 1, 'currency_id' => wallos_test_currency_id(2, 0), 'cycle' => 3, 'frequency' => 1, 'next_payment' => '2030-01-01'];

    $refused = [
        'a missing argument' => array_diff_key($valid, ['name' => true]),
        'an unknown argument' => $valid + ['user_id' => 1],
        'a wrong type' => ['price' => 'free'] + $valid,
        'a value outside the enum' => ['cycle' => 9] + $valid,
        'a list of the wrong items' => $valid + ['category_id' => ['one']],
        'a number below its minimum' => ['price' => -5] + $valid,
        'an integer above its maximum' => ['frequency' => 367] + $valid,
    ];
    foreach ($refused as $case => $arguments) {
        [$response, $isError] = wallos_mcp_tool('add_subscription', $arguments);
        assert_same([false, true], [$response['success'] ?? null, $isError], "$case is a tool error");
    }
    assert_same($before, $db->querySingle('SELECT COUNT(*) FROM subscriptions'), 'nothing added');

    [$response, $isError] = wallos_mcp_tool('get_monthly_cost', ['month' => 13, 'year' => 2030]);
    assert_same([false, true], [$response['success'] ?? null, $isError], 'a month outside 1-12 is refused');

    [$response, $isError] = wallos_mcp_tool('add_subscription', ['next_payment' => 'soon'] + $valid);
    assert_same([false, true, 'Invalid date'], [$response['success'] ?? null, $isError, $response['title'] ?? null], 'what the endpoint refuses is a tool error too');
});
