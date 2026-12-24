<?php
// MCP calls sign in with a read-only SQL key in the WaSQL_aikey header, which user.php copies to $_REQUEST['aikey'].
// An admin login (WaSQL_auth or a cookie) is NOT accepted for MCP, so an AI tool never needs an admin key.
// The web page and the func= calls below use the normal admin login.
global $DATABASE;
global $USER;
global $PASSTHRU;
global $wamcp_result;
// Detect a JSON-RPC POST BEFORE the auth check so an auth failure can be
// reported in-protocol. A bare {success:false} body fails MCP client schema
// validation ("expected 2.0"), which hides the real cause from the user.
$mcp_data = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $contentType = isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';
    if (strpos($contentType, 'application/json') !== false) {
        $input = file_get_contents('php://input');
        $data  = json_decode($input, true);
        if ($data && isset($data['jsonrpc']) && $data['jsonrpc'] === '2.0') {
            $mcp_data = $data;
        }
    }
}

if (is_array($mcp_data)) {
    loadExtras('aisql');
    $USER = aisqlUser(isset($_REQUEST['aikey']) ? $_REQUEST['aikey'] : '');
    if (!isset($USER['_id'])) {
        header('Content-Type: application/json');
        // Deliberately HTTP 200: a 401 makes MCP clients start an OAuth
        // discovery flow WaMCP does not implement, so the user sees an OAuth
        // error instead of this.
        $msg = 'Authentication required - the WaSQL_aikey header is missing or not valid. Copy the aikey from the DaSQL page of this server';
        if (isset($_REQUEST['_login_error']) && strlen($_REQUEST['_login_error'])) {
            $msg .= " ({$_REQUEST['_login_error']})";
        }
        echo json_encode(array('jsonrpc' => '2.0', 'id' => isset($mcp_data['id']) ? $mcp_data['id'] : null,
            'error' => array('code' => -32001, 'message' => $msg)));
        exit;
    }
}
elseif (!isAdmin()) {
    header('Content-Type: application/json');
    echo json_encode(array('success' => false, 'error' => 'Authentication required'));
    exit;
}

// MCP JSON-RPC over HTTP
if (is_array($mcp_data)) {
    header('Content-Type: application/json');
    // db_id from the URL path segment, if any (e.g. ?_menu=wamcp/mydb) — a
    // per-connection default. No other fallback: methods that don't need a db
    // (initialize, tools/list, databases, help, getuser) never look at this,
    // and tools that do need one require the db_id argument on the call itself
    // (enforced in wamcpDispatchTool) rather than silently picking one.
    $db_id = (isset($PASSTHRU[0]) && strlen($PASSTHRU[0])) ? $PASSTHRU[0] : '';
    wamcpHandleMcpRequest($mcp_data, $db_id);
    exit;
}

$func = isset($_REQUEST['func']) ? strtolower(trim($_REQUEST['func'])) : '';
$wamcp_result = array();

switch ($func) {
    case 'list_databases':
        $wamcp_result = wamcpListDatabases();
        header('Content-Type: application/json');
        echo json_encode(array('success' => true, 'databases' => $wamcp_result));
        exit;
    break;
    case 'query':
        $db_id = isset($_REQUEST['db_id']) ? $_REQUEST['db_id'] : '';
        $query = isset($_REQUEST['query']) ? $_REQUEST['query'] : '';
        if (empty($db_id)) {
            $wamcp_result = array('success' => false, 'error' => 'db_id is required');
        } else {
            $wamcp_result = wamcpQueryDatabase($db_id, $query);
        }
        header('Content-Type: application/json');
        echo json_encode($wamcp_result);
        exit;
    break;
    case 'queries':
        $db_id = isset($_REQUEST['db_id']) ? $_REQUEST['db_id'] : '';
        if (empty($db_id)) {
            $wamcp_result = array('success' => false, 'error' => 'db_id is required');
        } else {
            $wamcp_result = wamcpSeeRunningQueries($db_id);
        }
        header('Content-Type: application/json');
        echo json_encode($wamcp_result);
        exit;
    break;
    default:
        loadExtras('markdown');
        $apath=getWaSQLPath('php/admin');
        $md = getFileContents("{$apath}/wamcp.md");
        $docs=markdown2Html($md);
        setView('default', 1);
    break;
}
?>
