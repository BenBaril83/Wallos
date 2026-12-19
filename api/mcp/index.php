<?php
/*
This is a Model Context Protocol (MCP) server, for AI assistants such as Claude.
Add https://your-wallos/api/mcp/ to the assistant as a remote MCP server
(Streamable HTTP) and give it your API key in one of these ways:
- an "Authorization: Bearer <api key>" header,
- an "X-API-Key: <api key>" header,
- or, for clients that only take a URL, https://your-wallos/api/mcp/?api_key=<api key>.

It accepts POST requests with one JSON-RPC 2.0 message each, and answers
initialize, ping, tools/list and tools/call. A notification gets 202 with no body.
GET is refused with 405: there is no event stream.

The tools list, view, add, edit, delete, clone and renew subscriptions, mark them
as paid, give the cost of a month, and list the currencies, categories, payment
methods, household members and folders whose IDs a subscription needs. Each one
runs the API endpoint of the same purpose with the same API key, so it is limited
to that account and answers with that endpoint's JSON.

Example request:
{"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "get_subscription", "arguments": {"id": 1}}}

Example response:
{"jsonrpc": "2.0", "id": 1, "result": {"content": [{"type": "text", "text": "{\"success\":true,\"title\":\"subscription\",...}"}], "isError": false}}
*/

// A notice printed into the body would break the JSON.
ini_set('display_errors', '0');

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/version.php';
require_once '../../includes/mcp_server.php';

// The key is the only credential: no session is kept or handed out.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    wallos_mcp_send(405);
}

$mcpProtocolVersion = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
if ($mcpProtocolVersion !== null && !in_array($mcpProtocolVersion, WALLOS_MCP_PROTOCOL_VERSIONS, true)) {
    wallos_mcp_error(null, -32600, 'Unsupported MCP protocol version.', 400);
}

$mcpMessage = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($mcpMessage)) {
    wallos_mcp_error(null, -32700, 'Parse error.', 400);
}
$mcpId = $mcpMessage['id'] ?? null;
if (array_is_list($mcpMessage) || ($mcpMessage['jsonrpc'] ?? null) !== '2.0'
    || !(is_string($mcpId) || is_int($mcpId) || $mcpId === null)) {
    wallos_mcp_error(null, -32600, 'Send one JSON-RPC 2.0 message.', 400);
}

$mcpApiKey = wallos_mcp_api_key();
wallos_mcp_require_user($db, $mcpApiKey, $mcpId);

$mcpMethod = $mcpMessage['method'] ?? null;
// Notifications and answers to requests we never send need no reply.
if (!is_string($mcpMethod) || !array_key_exists('id', $mcpMessage)) {
    wallos_mcp_send(202);
}
$mcpParams = is_array($mcpMessage['params'] ?? null) ? $mcpMessage['params'] : [];

switch ($mcpMethod) {
    case 'initialize':
        wallos_mcp_result($mcpId, wallos_mcp_initialize_result($mcpParams, $version));
    case 'ping':
        wallos_mcp_result($mcpId, new stdClass());
    case 'tools/list':
        wallos_mcp_result($mcpId, ['tools' => wallos_mcp_tool_list()]);
    case 'tools/call':
        break;
    default:
        wallos_mcp_error($mcpId, -32601, 'Method not found.');
}

$mcpEndpoint = wallos_mcp_prepare_tool_call($mcpId, $mcpParams, $mcpApiKey);

// Endpoints print their answer and some end with exit, so it is put together on the way out.
register_shutdown_function('wallos_mcp_finish_tool_call', $mcpId, ob_get_level());
ob_start();

// The endpoint has to run at the top level, from its own directory, like a request of its own.
chdir(__DIR__ . '/../' . dirname($mcpEndpoint));
require basename($mcpEndpoint);
