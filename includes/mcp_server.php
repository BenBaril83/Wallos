<?php
/*
  Model Context Protocol (MCP) server for api/mcp/: lets an AI assistant read and
  change the subscriptions of the account the API key belongs to.

  Each tool runs the API endpoint that already does the job, so the assistant
  gets the same checks and answers as the app. The tools are listed in
  wallos_mcp_tools(): the arguments become the endpoint's form fields.

  Only the Streamable HTTP transport is offered, without a session or an event
  stream: every POST carries one JSON-RPC message and gets a JSON answer.
*/

const WALLOS_MCP_PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

// The endpoints take these flags as "true"; the rest of the flags as 1 or 0.
const WALLOS_MCP_TEXT_FLAGS = ['convert_currency', 'disabled_to_bottom'];

/** Sends one JSON-RPC message, or none with a body of null, and ends the request. */
function wallos_mcp_send($status, $message = null)
{
    http_response_code($status);
    header_remove('Set-Cookie');
    if ($message !== null) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

function wallos_mcp_result($id, $result)
{
    wallos_mcp_send(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
}

function wallos_mcp_error($id, $code, $message, $status = 200)
{
    wallos_mcp_send($status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
}

/** A tool answer: the endpoint's JSON as text, flagged when the endpoint said no. */
function wallos_mcp_tool_result($id, array $response)
{
    wallos_mcp_result($id, [
        'content' => [['type' => 'text', 'text' => json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]],
        'isError' => ($response['success'] ?? false) !== true,
    ]);
}

function wallos_mcp_tool_error($id, $message)
{
    wallos_mcp_tool_result($id, ['success' => false, 'title' => 'Invalid arguments', 'message' => $message]);
}

/**
 * The API key from "Authorization: Bearer", "X-API-Key" or "api_key" in the
 * query, for clients that can only be given a URL.
 */
function wallos_mcp_api_key()
{
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(\S+)$/i', $authorization, $matches)) {
        return $matches[1];
    }
    $key = $_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? $_GET['apiKey'] ?? '';

    return is_string($key) ? $key : '';
}

/** Ends the request with 401 unless the key belongs to an account. */
function wallos_mcp_require_user($db, $apiKey, $id)
{
    if ($apiKey !== '') {
        $stmt = $db->prepare('SELECT id FROM user WHERE api_key = :apiKey');
        $stmt->bindValue(':apiKey', $apiKey, SQLITE3_TEXT);
        if ($stmt->execute()->fetchArray(SQLITE3_ASSOC)) {
            return;
        }
    }

    header('WWW-Authenticate: Bearer realm="Wallos"');
    wallos_mcp_error($id, -32001, 'A valid Wallos API key is required.', 401);
}

/** The version the client asked for when it is one we speak, otherwise our latest. */
function wallos_mcp_initialize_result(array $params, $version)
{
    $requested = $params['protocolVersion'] ?? null;

    return [
        'protocolVersion' => in_array($requested, WALLOS_MCP_PROTOCOL_VERSIONS, true) ? $requested : WALLOS_MCP_PROTOCOL_VERSIONS[0],
        'capabilities' => ['tools' => ['listChanged' => false]],
        'serverInfo' => ['name' => 'wallos', 'title' => 'Wallos', 'version' => ltrim($version, 'v')],
        'instructions' => 'Wallos tracks subscriptions and recurring payments. Look up the ids of currencies, '
            . 'categories, payment methods, household members and folders with the list_* tools before adding '
            . 'or editing a subscription. Dates are YYYY-MM-DD.',
    ];
}

function wallos_mcp_tools()
{
    $id = ['type' => 'integer', 'description' => 'The subscription ID.'];
    $ids = fn($description) => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => $description];
    $date = fn($description) => ['type' => 'string', 'format' => 'date', 'description' => $description . ' (YYYY-MM-DD).'];
    $nullable = function (array $schema) {
        $schema['type'] = [$schema['type'], 'null'];
        $schema['description'] .= ' Null clears it.';
        return $schema;
    };
    $read = ['readOnlyHint' => true, 'openWorldHint' => false];
    $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false];

    $fields = [
        'name' => ['type' => 'string', 'description' => 'The name of the subscription.'],
        'price' => ['type' => 'number', 'minimum' => 0, 'description' => 'The price per payment.'],
        'currency_id' => ['type' => 'integer', 'description' => 'The currency ID, from list_currencies.'],
        'cycle' => ['type' => 'integer', 'enum' => [1, 2, 3, 4, 5], 'description' => 'The payment cycle: 1 days, 2 weeks, 3 months, 4 years, 5 one-time.'],
        'frequency' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 366, 'description' => 'How many cycles between payments, e.g. 3 with cycle 3 is every three months. Ignored for one-time purchases.'],
        'next_payment' => $date('The next payment date'),
        'start_date' => $date('The start date'),
        'auto_renew' => ['type' => 'boolean', 'description' => 'Whether the subscription renews by itself. One-time purchases never do.'],
        'payment_method_id' => ['type' => 'integer', 'description' => 'The payment method ID, from list_payment_methods.'],
        'payer_user_id' => $ids('The household members who pay, from list_household_members. The first one is the main payer.'),
        'category_id' => $ids('The categories, from list_categories. The first one is the main category.'),
        'folder_id' => ['type' => 'integer', 'description' => 'The folder ID, from list_folders.'],
        'notes' => ['type' => 'string', 'description' => 'Notes (Markdown).'],
        'url' => ['type' => 'string', 'description' => 'The website of the subscription.'],
        'logo_url' => ['type' => 'string', 'format' => 'uri', 'description' => 'An image URL to download as the logo.'],
        'notify' => ['type' => 'boolean', 'description' => 'Whether to send payment notifications.'],
        'notify_days_before' => ['type' => 'integer', 'minimum' => 0, 'description' => 'How many days before the payment to notify.'],
        'inactive' => ['type' => 'boolean', 'description' => 'Whether the subscription is inactive (cancelled).'],
        'cancellation_date' => $date('The cancellation date'),
        'replacement_subscription_id' => ['type' => 'integer', 'description' => 'For an inactive subscription, the ID of the subscription that replaced it.'],
    ];
    $editFields = $fields;
    foreach (['payment_method_id', 'folder_id', 'notify_days_before', 'cancellation_date', 'replacement_subscription_id'] as $clearable) {
        $editFields[$clearable] = $nullable($fields[$clearable]);
    }
    $editFields['remove_logo'] = ['type' => 'boolean', 'description' => 'Leave the subscription without a logo.'];

    $subscriptionAction = fn($name, $title, $description, $endpoint, $annotations) => [
        'name' => $name, 'title' => $title, 'description' => $description, 'endpoint' => $endpoint,
        'inputSchema' => ['type' => 'object', 'properties' => ['id' => $id], 'required' => ['id']],
        'annotations' => $annotations,
    ];
    $lookup = fn($name, $title, $description, $endpoint) => [
        'name' => $name, 'title' => $title, 'description' => $description, 'endpoint' => $endpoint,
        'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        'annotations' => $read,
    ];

    return [
        [
            'name' => 'list_subscriptions',
            'title' => 'List subscriptions',
            'description' => 'Lists the subscriptions, optionally filtered, with their price, cycle, next payment, category, payer and payment method.',
            'endpoint' => 'subscriptions/get_subscriptions.php',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'state' => ['type' => 'integer', 'enum' => [0, 1], 'description' => 'Only active (0) or only inactive (1) subscriptions.'],
                'category' => $ids('Only subscriptions in these categories.'),
                'member' => $ids('Only subscriptions paid by these household members.'),
                'payment' => $ids('Only subscriptions paid with these payment methods.'),
                'sort' => ['type' => 'string', 'enum' => ['next_payment', 'name', 'id', 'price', 'payer_user_id', 'category_id', 'payment_method_id', 'inactive', 'alphanumeric'], 'description' => 'The order, next_payment by default.'],
                'disabled_to_bottom' => ['type' => 'boolean', 'description' => 'Put inactive subscriptions last.'],
                'convert_currency' => ['type' => 'boolean', 'description' => 'Give the prices in the main currency.'],
            ]],
            'annotations' => $read,
        ],
        [
            'name' => 'get_subscription',
            'title' => 'Get a subscription',
            'description' => 'Gives every detail of one subscription.',
            'endpoint' => 'subscriptions/get_subscription.php',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'id' => $id,
                'convert_currency' => ['type' => 'boolean', 'description' => 'Give the price in the main currency.'],
            ], 'required' => ['id']],
            'annotations' => $read,
        ],
        [
            'name' => 'add_subscription',
            'title' => 'Add a subscription',
            'description' => 'Adds a subscription and gives its ID as subscriptionId.',
            'endpoint' => 'subscriptions/set_subscriptions.php',
            'fixed' => ['action' => 'add'],
            'inputSchema' => ['type' => 'object', 'properties' => $fields, 'required' => ['name', 'price', 'currency_id', 'cycle', 'frequency', 'next_payment']],
            'annotations' => $write,
        ],
        [
            'name' => 'edit_subscription',
            'title' => 'Edit a subscription',
            'description' => 'Changes the given fields of a subscription and leaves the others as they are.',
            'endpoint' => 'subscriptions/set_subscriptions.php',
            'fixed' => ['action' => 'edit'],
            'inputSchema' => ['type' => 'object', 'properties' => ['id' => $id] + $editFields, 'required' => ['id']],
            'annotations' => $write + ['idempotentHint' => true],
        ],
        $subscriptionAction('delete_subscription', 'Delete a subscription', 'Deletes a subscription for good. Marking it inactive keeps its history instead.',
            'subscriptions/set_subscriptions.php', ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false])
            + ['fixed' => ['action' => 'delete']],
        $subscriptionAction('clone_subscription', 'Clone a subscription', 'Adds a copy of a subscription and gives its ID as subscriptionId.',
            'subscriptions/clone.php', $write),
        $subscriptionAction('renew_subscription', 'Renew a subscription', 'Moves the next payment of a subscription that does not renew by itself one period forward.',
            'subscriptions/renew.php', $write),
        $subscriptionAction('mark_subscription_paid', 'Mark as paid', 'Marks a subscription as paid for its current cycle.',
            'subscriptions/mark_paid.php', $write + ['idempotentHint' => true]),
        $subscriptionAction('unmark_subscription_paid', 'Unmark as paid', 'Clears the paid mark of a subscription.',
            'subscriptions/unmark_paid.php', $write + ['idempotentHint' => true]),
        [
            'name' => 'get_monthly_cost',
            'title' => 'Get the cost of a month',
            'description' => 'Gives the total of the payments due in a month, in the main currency.',
            'endpoint' => 'subscriptions/get_monthly_cost.php',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'month' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'description' => 'The month (1-12).'],
                'year' => ['type' => 'integer', 'minimum' => 1970, 'maximum' => 9999, 'description' => 'The year.'],
            ], 'required' => ['month', 'year']],
            'annotations' => $read,
        ],
        $lookup('list_currencies', 'List currencies', 'Lists the currencies with their IDs, and gives the ID of the main currency.', 'currencies/get_currencies.php'),
        $lookup('list_categories', 'List categories', 'Lists the categories with their IDs.', 'categories/get_categories.php'),
        $lookup('list_payment_methods', 'List payment methods', 'Lists the payment methods with their IDs.', 'payment_methods/get_payment_methods.php'),
        $lookup('list_household_members', 'List household members', 'Lists the household members who can pay for a subscription, with their IDs.', 'household/get_household.php'),
        $lookup('list_folders', 'List folders', 'Lists the folders subscriptions can be grouped in, with their IDs.', 'folders/get_folders.php'),
    ];
}

/** What tools/list shows: the tools without the endpoint behind them. */
function wallos_mcp_tool_list()
{
    return array_map(fn($tool) => array_diff_key($tool, ['endpoint' => true, 'fixed' => true]), wallos_mcp_tools());
}

/** Whether a value fits a property of an input schema. */
function wallos_mcp_value_fits($value, array $schema)
{
    foreach ((array) $schema['type'] as $type) {
        $fits = match ($type) {
            'null' => $value === null,
            'boolean' => is_bool($value),
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
            'number' => is_int($value) || is_float($value),
            'string' => is_string($value),
            'array' => is_array($value) && array_is_list($value)
                && count(array_filter($value, fn($item) => wallos_mcp_value_fits($item, $schema['items']))) === count($value),
            default => false,
        };
        if ($fits && $value !== null && isset($schema['enum']) && !in_array($value, $schema['enum'], false)) {
            return false;
        }
        // Not every endpoint checks the bounds, so they are kept here.
        if ($fits && ($type === 'integer' || $type === 'number')
            && ($value < ($schema['minimum'] ?? $value) || $value > ($schema['maximum'] ?? $value))) {
            return false;
        }
        if ($fits) {
            return true;
        }
    }

    return false;
}

/** Turns an argument into the form value the endpoint expects. */
function wallos_mcp_form_value($name, $value)
{
    if (is_bool($value)) {
        return in_array($name, WALLOS_MCP_TEXT_FLAGS, true) ? ($value ? 'true' : 'false') : ($value ? '1' : '0');
    }
    if (is_array($value)) {
        return implode(',', array_map('intval', $value));
    }
    if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
        $value = (int) $value;
    }

    return $value === null ? '' : (string) $value;
}

/**
 * Checks the arguments of a tools/call request and sets up the request the
 * tool's endpoint will read. Returns the endpoint, relative to api/.
 */
function wallos_mcp_prepare_tool_call($id, array $params, $apiKey)
{
    $name = $params['name'] ?? null;
    $tools = array_column(wallos_mcp_tools(), null, 'name');
    if (!is_string($name) || !isset($tools[$name])) {
        wallos_mcp_error($id, -32602, 'Unknown tool.');
    }
    $tool = $tools[$name];

    $arguments = $params['arguments'] ?? [];
    if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
        wallos_mcp_tool_error($id, 'The arguments must be an object.');
    }
    $properties = (array) $tool['inputSchema']['properties'];
    foreach ($tool['inputSchema']['required'] ?? [] as $required) {
        if (!array_key_exists($required, $arguments)) {
            wallos_mcp_tool_error($id, "\"$required\" is required.");
        }
    }

    $form = [];
    foreach ($arguments as $argument => $value) {
        if (!isset($properties[$argument])) {
            wallos_mcp_tool_error($id, "\"$argument\" is not an argument of $name.");
        }
        if (!wallos_mcp_value_fits($value, $properties[$argument])) {
            wallos_mcp_tool_error($id, "\"$argument\" does not fit: " . $properties[$argument]['description']);
        }
        // An empty filter list would reach the endpoint as a filter on nothing.
        if ($value === [] && ($tool['annotations']['readOnlyHint'] ?? false)) {
            continue;
        }
        $form[$argument] = wallos_mcp_form_value($argument, $value);
    }

    $_POST = $_REQUEST = ($tool['fixed'] ?? []) + $form + ['api_key' => $apiKey];
    $_GET = $_FILES = $_COOKIE = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';

    return $tool['endpoint'];
}

/**
 * Collects what the endpoint printed, which it may end with exit, and answers
 * with it. Run on shutdown, before PHP sends the buffered output.
 */
function wallos_mcp_finish_tool_call($id, $level)
{
    $output = '';
    while (ob_get_level() > $level) {
        $output = ob_get_clean() . $output;
    }

    $response = json_decode($output, true);
    if (!is_array($response)) {
        $response = ['success' => false, 'title' => 'Unexpected response', 'message' => 'The tool did not finish. Try again or check the server logs.'];
    }

    wallos_mcp_tool_result($id, $response);
}
