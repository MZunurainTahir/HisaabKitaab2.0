<?php
declare(strict_types=1);

/**
 * HisaabKitab JSON API  (single endpoint, resource chosen with ?r=...)
 *
 *   GET    ?r=state                      whole ledger for the logged-in user
 *   POST   ?r=expenses                   create
 *   PUT    ?r=expenses&id=N              update (correction)
 *   DELETE ?r=expenses&id=N              soft delete
 *   POST   ?r=expenses_restore&id=N      undo a delete
 *   POST   ?r=expenses_repeat&id=N       copy an expense dated today
 *   POST   ?r=members      {name}        add member
 *   DELETE ?r=members&name=X             remove member
 *   PUT    ?r=budget       {budget}      set trip budget
 *   POST   ?r=settlements  {from,to,amount}
 *   POST   ?r=import       {...backup}   replace ledger from a JSON backup
 *   POST   ?r=reset                      reload the 8 sample records
 *   DELETE ?r=activity                   clear the activity log
 *
 * Every response is JSON: {"ok":true,...} or {"ok":false,"error":{"code","message","field"}}.
 * Every non-GET request needs the X-CSRF-Token header and a JSON body.
 */

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/Ledger.php';

security_headers();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function fail(ApiException $e): never
{
    $err = ['code' => $e->errorCode, 'message' => $e->getMessage()];
    if ($e->field !== null) {
        $err['field'] = $e->field;
    }
    respond($e->status, ['ok' => false, 'error' => $err]);
}

function read_json_body(): array
{
    $ctype = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    if (!str_starts_with($ctype, 'application/json')) {
        throw new ApiException(415, 'Content-Type must be application/json.', 'unsupported_media_type');
    }
    $raw = file_get_contents('php://input', false, null, 0, 1_600_001);
    if ($raw === false || strlen($raw) > 1_600_000) {
        throw new ApiException(413, 'Request body too large.', 'too_large');
    }
    try {
        $data = json_decode($raw === '' ? '{}' : $raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ApiException(400, 'Request body is not valid JSON.', 'bad_json');
    }
    if (!is_array($data)) {
        throw new ApiException(400, 'JSON body must be an object.', 'bad_json');
    }
    return $data;
}

function id_param(): int
{
    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) {
        throw new ApiException(400, 'A valid numeric id is required.', 'bad_request', 'id');
    }
    return $id;
}

try {
    start_secure_session();
    $method = $_SERVER['REQUEST_METHOD'];
    $res = (string) ($_GET['r'] ?? '');

    // 1. Authentication: session must belong to a logged-in user who owns a trip.
    $trip = current_trip_id();
    if ($trip === null) {
        throw new ApiException(401, 'Please sign in to continue.', 'unauthenticated');
    }

    // 2. CSRF + same-origin check for everything that changes data.
    if ($method !== 'GET') {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($origin !== null && parse_url($origin, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
            throw new ApiException(403, 'Cross-origin request blocked.', 'forbidden');
        }
        if (!csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            throw new ApiException(403, 'Security token missing or invalid. Please reload the page.', 'csrf');
        }
    }

    $allowed = [
        'state' => ['GET'], 'expenses' => ['POST', 'PUT', 'DELETE'], 'expenses_restore' => ['POST'], 'expenses_repeat' => ['POST'],
        'members' => ['POST', 'DELETE'], 'budget' => ['PUT'], 'settlements' => ['POST'], 'import' => ['POST'],
        'reset' => ['POST'], 'activity' => ['DELETE'],
    ];
    if (!isset($allowed[$res])) {
        throw new ApiException(404, 'Unknown resource.', 'not_found');
    }
    if (!in_array($method, $allowed[$res], true)) {
        header('Allow: ' . implode(', ', $allowed[$res]));
        throw new ApiException(405, "Method $method not allowed for $res.", 'method_not_allowed');
    }

    $body = ($method === 'GET' || $method === 'DELETE') ? [] : read_json_body();

    switch ($res . ' ' . $method) {
        case 'state GET':
            // Artificial delay only for demos of the loading state (?delay=ms, capped).
            $delay = (int) ($_GET['delay'] ?? 0);
            if ($delay > 0 && getenv('HISAAB_DEBUG') === '1') {
                usleep(min($delay, 3000) * 1000);
            }
            respond(200, ['ok' => true, 'state' => Ledger::state($trip)]);

        case 'expenses POST':
            $id = Ledger::createExpense($trip, $body);
            respond(201, ['ok' => true, 'id' => $id, 'message' => 'Expense successfully added', 'state' => Ledger::state($trip)]);

        case 'expenses PUT':
            Ledger::updateExpense($trip, id_param(), $body);
            respond(200, ['ok' => true, 'message' => 'Correction successfully saved', 'state' => Ledger::state($trip)]);

        case 'expenses DELETE':
            $id = id_param();
            Ledger::deleteExpense($trip, $id);
            respond(200, ['ok' => true, 'id' => $id, 'message' => 'Expense deleted', 'state' => Ledger::state($trip)]);

        case 'expenses_restore POST':
            Ledger::restoreExpense($trip, id_param());
            respond(200, ['ok' => true, 'message' => 'Action undone', 'state' => Ledger::state($trip)]);

        case 'expenses_repeat POST':
            $id = Ledger::repeatExpense($trip, id_param());
            respond(201, ['ok' => true, 'id' => $id, 'message' => 'Expense repeated for today', 'state' => Ledger::state($trip)]);

        case 'members POST':
            $name = Ledger::addMember($trip, $body['name'] ?? null);
            respond(201, ['ok' => true, 'message' => "$name joined the group", 'state' => Ledger::state($trip)]);

        case 'members DELETE':
            Ledger::removeMember($trip, $_GET['name'] ?? null);
            respond(200, ['ok' => true, 'message' => 'Member removed', 'state' => Ledger::state($trip)]);

        case 'budget PUT':
            Ledger::setBudget($trip, $body['budget'] ?? null);
            respond(200, ['ok' => true, 'message' => 'Budget saved', 'state' => Ledger::state($trip)]);

        case 'settlements POST':
            Ledger::settle($trip, $body);
            respond(201, ['ok' => true, 'message' => 'Payment recorded', 'state' => Ledger::state($trip)]);

        case 'import POST':
            $n = Ledger::importState($trip, $body);
            respond(200, ['ok' => true, 'message' => "Successfully imported $n entries", 'state' => Ledger::state($trip)]);

        case 'reset POST':
            Ledger::seedSample($trip);
            respond(200, ['ok' => true, 'message' => 'Demo dataset restored', 'state' => Ledger::state($trip)]);

        case 'activity DELETE':
            Ledger::clearLog($trip);
            respond(200, ['ok' => true, 'message' => 'Activity log cleared', 'state' => Ledger::state($trip)]);
    }
    throw new ApiException(404, 'Unknown resource.', 'not_found');
} catch (ApiException $e) {
    fail($e);
} catch (Throwable $e) {
    error_log('HisaabKitab API error: ' . $e->getMessage());        // details go to the server log only
    respond(500, ['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'Something went wrong on the server. Please try again.']]);
}
