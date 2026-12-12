<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
}
function invoke(object $object, string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod($object, $method))->invoke($object, ...$arguments);
}
function vehicle(): SmartcarVehicle
{
    $v = new SmartcarVehicle();
    $v->Create();
    $v->properties['VehicleID'] = 'vehicle-test';
    $v->properties['UserID'] = 'user-test';
    $v->properties['Permissions'] = '["control_charge","control_security","control_navigation"]';
    invoke($v, 'CreateProfile');
    return $v;
}
function splitter(): SmartcarSplitter
{
    $s = new SmartcarSplitter();
    $s->Create();
    $s->attributes['ApplicationAccessToken'] = 'test-fixture-only';
    $s->attributes['TokenExpiresAt'] = time() + 3600;
    return $s;
}
function signal(SmartcarVehicle $v, string $code, array $body, string $timestamp = '2026-10-10T10:00:00.500Z'): void
{
    $v->ProcessWebhookSignals(json_encode(['vehicleId'=>'vehicle-test', 'data'=>['signals'=>[
        ['code'=>$code, 'status'=>['value'=>'SUCCESS'], 'body'=>$body, 'meta'=>['oemUpdatedAt'=>$timestamp]]
    ]]], JSON_THROW_ON_ERROR));
}
function value(SmartcarVehicle $v, string $ident): mixed
{
    return GetValue($v->GetIDForIdent($ident));
}
function rejects(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (InvalidArgumentException $exception) {
        check(true, $message);
        return;
    }
    check(false, $message);
}
function commandResponse(int $status, string $outcome, array $headers = [], array $data = []): array
{
    return ['statusCode'=>$status, 'headers'=>$headers, 'body'=>json_encode([
        'data'=>['attributes'=>['status'=>['value'=>$outcome]]] + $data
    ])];
}

// Every concrete current V3 signal is exercised using its official body example.
$fixture = json_decode(file_get_contents(__DIR__ . '/fixtures/smartcar-v3.json'), true, 512, JSON_THROW_ON_ERROR);
check(count($fixture['signals']) === 93, 'Current V3 signal inventory');
foreach ($fixture['signals'] as $example) {
    $v = vehicle();
    $definition = invoke($v, 'GetSignalDefinition', $example['code'], $example['body']);
    check(($definition['known'] ?? false) === true, 'Explicit mapping: ' . $example['code']);
    signal($v, $example['code'], $example['body']);
    check(count($v->variables) > 1, 'Official signal example produces data: ' . $example['code']);
    $rows = invoke($v, 'BuildVariableSelectionRows');
    $types = [];
    foreach ($rows as $row) {
        $types[$row['Ident']] = IPS_GetVariable($v->GetIDForIdent($row['Ident']));
    }
    $v->properties['Permissions'] = '[]';
    $v->properties['VariableSelection'] = json_encode(array_map(static fn($row) => array_replace($row, ['Active'=>false]), $rows));
    $v->ApplyChanges();
    $v->attributes['LastSuccessfulSignalPayloads'] = '{}';
    $v->properties['VariableSelection'] = json_encode($rows);
    $v->ApplyChanges();
    $allCreated = true;
    $typesPreserved = true;
    foreach ($types as $ident => $oldVariable) {
        $id = $v->GetIDForIdent($ident);
        $allCreated = $allCreated && $id !== 0;
        $typesPreserved = $typesPreserved && $id !== 0 && IPS_GetVariable($id)['VariableType'] === $oldVariable['VariableType'] && IPS_GetVariable($id)['VariableProfile'] === $oldVariable['VariableProfile'];
    }
    check($allCreated, 'All checkboxes recreate variables without cache: ' . $example['code']);
    check($typesPreserved, 'Reselected signal variables keep their types and profiles: ' . $example['code']);
}

$v = vehicle();
signal($v, 'location-isathome', ['value'=>false]);
check(value($v, 'IsAtHome') === false, 'IsAtHome preserves false');
signal($v, 'charge-wattage', ['value'=>7, 'unit'=>'watts']);
check(value($v, 'ChargeWattage') === 7.0, 'Power raw value is used directly as kW');
signal($v, 'charge-timetocomplete', ['value'=>45.5, 'unit'=>'minutes']);
check(value($v, 'ChargeTimeRemainingMinutes') === 45.5, 'Duration stays decimal minutes');
signal($v, 'charge-ischargingportflapopen', ['value'=>true]);
check(value($v, 'ChargingPortFlap') === 'OPEN', 'Charge port value field');
signal($v, 'charge-ischargingportflapopen', ['value'=>false]);
check(value($v, 'ChargingPortFlap') === 'CLOSED', 'Charge port closed');
signal($v, 'closure-sunroof', ['isOpen'=>true]);
check(value($v, 'Sunroof') === 'OPEN', 'Sunroof still uses isOpen');
signal($v, 'internalcombustionengine-oillife', ['value'=>80, 'unit'=>'percent']);
signal($v, 'diagnostics-oillife', ['status'=>'ALERT', 'description'=>'Service required']);
check(value($v, 'OilLife') === 80.0, 'OilLife measurement preserved');
check(value($v, 'DiagnosticsOilLife') === 'ALERT', 'Separate diagnostic status');
check(value($v, 'DiagnosticsOilLifeDescription') === 'Service required', 'Diagnostic description');

$v = vehicle();
signal($v, 'tractionbattery-stateofcharge', ['value'=>80, 'unit'=>'percent']);
signal($v, 'tractionbattery-stateofcharge', ['value'=>20, 'unit'=>'percent'], '2026-10-10T10:00:00.100Z');
check(value($v, 'BatteryLevel') === 80.0, 'Older value within the same second rejected');
$cache = json_decode($v->attributes['LastSuccessfulSignalPayloads'], true);
check($cache['tractionbattery-stateofcharge']['body']['value'] === 80, 'Older signal does not overwrite cache');
signal($v, 'tractionbattery-stateofcharge', ['value'=>null, 'unit'=>'percent'], '2026-10-10T10:01:00Z');
check(value($v, 'BatteryLevel') === 80.0, 'Null with unit is not fabricated as zero');
signal($v, 'tractionbattery-stateofcharge', ['value'=>0, 'unit'=>'percent'], '2026-10-10T10:00:01Z');
check(value($v, 'BatteryLevel') === 0.0, 'Real zero remains valid; null did not advance timestamp');
signal($v, 'location-preciselocation', ['latitude'=>47.0, 'longitude'=>8.0]);
signal($v, 'location-preciselocation', ['latitude'=>47.5, 'longitude'=>null]);
check(value($v, 'Longitude') === 8.0 && value($v, 'Latitude') === 47.5, 'Null coordinate preserves previous value');
$cache = json_decode($v->attributes['LastSuccessfulSignalPayloads'], true);
check((float)$cache['location-preciselocation']['body']['longitude'] === 8.0, 'Cache retains valid partial coordinates');

$v = vehicle();
signal($v, 'wheel-tires', ['unit'=>'kPa', 'values'=>[['row'=>0, 'column'=>0, 'tirePressure'=>250]]]);
check(value($v, 'TireFrontLeft') === 2.5 && !isset($v->variables['TireBackRight']), 'Missing tires not fabricated');
signal($v, 'wheel-tires', ['unit'=>'kPa', 'values'=>[['row'=>2, 'column'=>0, 'tirePressure'=>300]]]);
check(value($v, 'TireRow2Column0') === 3.0, 'Additional wheel rows');
signal($v, 'wheel-tires', ['unit'=>'kPa', 'values'=>[['row'=>0.0, 'column'=>1.0, 'tirePressure'=>260]]]);
check(value($v, 'TireFrontRight') === 2.6, 'Integer-format numeric wheel positions');
signal($v, 'charge-chargelimits', ['values'=>[['type'=>'GLOBAL', 'limit'=>80]]]);
check(!isset($v->variables['ChargeLimit']) && isset($v->variables['ChargeLimitsValues']), 'Optional activeLimit does not create wrong variable type');
signal($v, 'charge-chargelimits', ['activeLimit'=>80, 'values'=>[], 'unit'=>'percent']);
check(value($v, 'ChargeLimit') === 80.0, 'Later activeLimit remains numeric');
$legacy = vehicle();
$legacy->RegisterVariableString('ChargeLimit', 'Legacy limit', '', 123);
$legacyID = $legacy->GetIDForIdent('ChargeLimit');
$legacy->SetValue('ChargeLimit', '{"values":[]}');
signal($legacy, 'charge-chargelimits', ['activeLimit'=>85,'unit'=>'percent']);
check($legacy->GetIDForIdent('ChargeLimit') === $legacyID && value($legacy,'ChargeLimit') === '{"values":[]}', 'Legacy variable and its archive identity preserved');
check(value($legacy,'ChargeLimitPercent') === 85.0, 'Correct numeric variable for legacy JSON installation');
signal($v, 'future-signal', ['value'=>10]);
signal($v, 'future-signal', ['value'=>10.5]);
check(value($v, 'Sig_future_signal') === 10.5, 'Unknown numeric signal keeps fractional precision');

// Checked variables must exist after saving, even without current data or a cache.
$v = vehicle();
$v->properties['VariableSelection'] = json_encode([
    ['Ident'=>'Longitude', 'Active'=>true, 'Name'=>'Längengrad', 'Kind'=>'Signal', 'Source'=>'location-preciselocation / longitude'],
    ['Ident'=>'Latitude', 'Active'=>false, 'Name'=>'Breitengrad', 'Kind'=>'Signal', 'Source'=>'location-preciselocation / latitude']
], JSON_THROW_ON_ERROR);
$v->ApplyChanges();
check($v->GetIDForIdent('Longitude') !== 0, 'Checking longitude creates it without a payload or cache');
check(IPS_GetVariable($v->GetIDForIdent('Longitude'))['VariableType'] === VARIABLETYPE_FLOAT && IPS_GetVariable($v->GetIDForIdent('Longitude'))['VariableProfile'] === 'SMCAR.LatLon', 'Selected longitude has its numeric type and coordinate profile');
check(value($v, 'Longitude') === 0.0 && !$v->GetIDForIdent('Latitude'), 'Selected missing coordinates get their type default; unchecked coordinates stay absent');
check($v->parentRequests === [], 'Saving variable selection does not require a vehicle API call');
signal($v, 'location-preciselocation', ['latitude'=>47.0, 'longitude'=>8.0]);
$id = $v->GetIDForIdent('Longitude');
$v->attributes['LastSuccessfulSignalPayloads'] = '{}';
$v->ApplyChanges();
check($v->GetIDForIdent('Longitude') === $id && value($v, 'Longitude') === 8.0, 'Saving selection preserves existing IDs and real values');
$v->properties['VariableSelection'] = '[{"Ident":"Longitude","Active":false}]';
$v->ApplyChanges();
check(!$v->GetIDForIdent('Longitude'), 'Unchecking longitude removes it');
$v->properties['VariableSelection'] = '[{"Ident":"Longitude","Active":true}]';
$v->ApplyChanges();
check($v->GetIDForIdent('Longitude') !== 0 && value($v, 'Longitude') === 0.0, 'Rechecking longitude recreates it while cache is empty');

$v = vehicle();
signal($v, 'tractionbattery-nominalcapacity', ['capacity'=>null, 'source'=>null, 'availableCapacities'=>[], 'unit'=>'kWh']);
check(value($v, 'BatteryAvailableCapacities') === '[]', 'Rollback restores empty supplemental list handling');
$v->UnregisterVariable('BatteryAvailableCapacities');
$v->attributes['LastSuccessfulSignalPayloads'] = '{}';
$v->properties['VariableSelection'] = '[{"Ident":"BatteryAvailableCapacities","Active":true}]';
$v->ApplyChanges();
check($v->GetIDForIdent('BatteryAvailableCapacities') !== 0 && value($v, 'BatteryAvailableCapacities') === '', 'Selected empty extra is created even without cache data');

$v = vehicle();
signal($v, 'wheel-tires', ['values'=>[['row'=>2, 'column'=>0, 'tirePressure'=>300]], 'unit'=>'kPa']);
$v->properties['VariableSelection'] = '[{"Ident":"TireRow2Column0","Active":false}]';
$v->ApplyChanges();
$v->attributes['LastSuccessfulSignalPayloads'] = '{}';
$v->properties['VariableSelection'] = '[{"Ident":"TireRow2Column0","Active":true}]';
$v->ApplyChanges();
check(IPS_GetVariable($v->GetIDForIdent('TireRow2Column0'))['VariableType'] === VARIABLETYPE_FLOAT && IPS_GetVariable($v->GetIDForIdent('TireRow2Column0'))['VariableProfile'] === 'SMCAR.Pressure', 'Body-dependent tire selection retains type and profile without cached tire data');

$v = vehicle();
signal($v, 'future-number', ['value'=>10.5]);
$v->properties['VariableSelection'] = '[{"Ident":"Sig_future_number","Active":false}]';
$v->ApplyChanges();
$v->attributes['LastSuccessfulSignalPayloads'] = '{}';
$v->properties['VariableSelection'] = '[{"Ident":"Sig_future_number","Active":true}]';
$v->ApplyChanges();
check(IPS_GetVariable($v->GetIDForIdent('Sig_future_number'))['VariableType'] === VARIABLETYPE_FLOAT, 'Unknown numeric signal retains its type when reselected without data');

$v = vehicle();
$v->RegisterVariableInteger('LegacySignal', 'Mein eigener Name', '', 543);
$v->SetValue('LegacySignal', 42);
$v->properties['VariableSelection'] = '[{"Ident":"LegacySignal","Active":false}]';
$v->ApplyChanges();
check(!$v->GetIDForIdent('LegacySignal'), 'Existing signal can be deselected');
$v->properties['VariableSelection'] = '[{"Ident":"LegacySignal","Active":true}]';
$v->ApplyChanges();
$id = $v->GetIDForIdent('LegacySignal');
check(IPS_GetVariable($id)['VariableType'] === VARIABLETYPE_INTEGER && IPS_GetObject($id)['ObjectName'] === 'Mein eigener Name' && IPS_GetObject($id)['ObjectPosition'] === 543, 'A selected legacy variable is recreated with its saved type, name and position');

// Symcon normally overlays saved List columns by row index, not by Ident.
$v = vehicle();
$savedRows = [['Ident'=>'Longitude', 'Active'=>false], ['Ident'=>'Latitude', 'Active'=>true]];
$v->properties['VariableSelection'] = json_encode($savedRows);
signal($v, 'location-preciselocation', ['latitude'=>47.0, 'longitude'=>8.0, 'heading'=>0, 'direction'=>'NORTH', 'locationType'=>'PRECISE']);
$form = json_decode($v->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
$list = array_values(array_filter($form['elements'], static fn($element) => ($element['name'] ?? '') === 'VariableSelection'))[0];
$effectiveRows = $list['values'];
if ($list['loadValuesFromConfiguration'] ?? true) {
    foreach ($savedRows as $index => $savedRow) {
        $effectiveRows[$index] = array_replace($effectiveRows[$index] ?? [], $savedRow);
    }
}
$longitudeRows = array_values(array_filter($effectiveRows, static fn($row) => $row['Name'] === 'Längengrad'));
check(count($longitudeRows) === 1 && $longitudeRows[0]['Ident'] === 'Longitude' && $longitudeRows[0]['Active'] === false, 'Sorted or newly discovered rows do not show another Ident or checkbox under longitude');
check(count(array_unique(array_column($effectiveRows, 'Ident'))) === count($effectiveRows), 'Saved row indices cannot introduce duplicate variable identifiers');
$latitudeRows = array_values(array_filter($effectiveRows, static fn($row) => $row['Name'] === 'Breitengrad'));
check($latitudeRows[0]['Ident'] === 'Latitude' && $latitudeRows[0]['Active'] === true, 'Other saved checkbox choices remain attached to the correct Ident');

// Parent interface warnings must not precede the configuration form JSON.
$v = vehicle();
$v->parentResponder = static function (string $json): string {
    trigger_error('Kann für die Instanz #18918 das Interface nicht finden', E_USER_WARNING);
    return '';
};
$previousWarnings = [];
set_error_handler(static function (int $severity, string $message) use (&$previousWarnings): bool {
    $previousWarnings[] = $message;
    return true;
});
try {
    ob_start();
    try {
        $form = json_decode($v->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
    } finally {
        $output = ob_get_clean();
    }
    check($output === '' && isset($form['elements'], $form['actions']), 'Missing parent interface warning does not pollute the form JSON output');
    check(in_array('VariableSelection', array_column($form['elements'], 'name'), true), 'Variable selection remains editable when the splitter interface is unavailable');
    $debug = array_values(array_filter($v->debug, static fn($line) => $line[0] === 'WebhookOverview/Error'));
    check(count($debug) === 1 && str_contains($debug[0][1], '#18918'), 'Original missing-interface cause remains available in debug');
    trigger_error('After failed overview request', E_USER_WARNING);
    check($previousWarnings === ['After failed overview request'], 'Scoped parent-warning handler restores the previous handler after failure');
    $v->parentResponder = static fn(string $json): string => '{"success":true,"webhooks":[]}';
    $form = json_decode($v->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
    trigger_error('After successful overview request', E_USER_WARNING);
    check($previousWarnings === ['After failed overview request','After successful overview request'], 'Previous error handler is also restored after a successful parent call');
} finally {
    restore_error_handler();
}
$v->parentResponder = static function (string $json): string { throw new RuntimeException('Parent module is unavailable'); };
check(isset(json_decode($v->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR)['elements']), 'Parent exceptions also allow the vehicle form to load');
$v->parentResponder = static fn(string $json): string => 'invalid-json';
$overview = invoke($v, 'GetWebhookOverviewFromParent');
check(!$overview['success'] && $overview['error'] === 'Ungültige Antwort vom Splitter.', 'Malformed overview responses retain their distinct error result');

// Existing vehicles keep their raw kW interpretation by default.
$v = vehicle();
signal($v, 'charge-wattage', ['value'=>6, 'unit'=>'watts']);
$id = $v->GetIDForIdent('ChargeWattage');
check(value($v, 'ChargeWattage') === 6.0, 'Power value is used directly as kW even when labelled watts');
$v->SetValue('ChargeWattage', 0.006);
$v->ApplyChanges();
check($v->GetIDForIdent('ChargeWattage') === $id && value($v, 'ChargeWattage') === 6.0, 'Saving restores a previously divided value from cache without changing its ID');
$cache = json_decode($v->attributes['LastSuccessfulSignalPayloads'], true);
check($cache['charge-wattage']['body'] === ['value'=>6,'unit'=>'watts'], 'Direct kW handling preserves original API raw data and unit');
signal($v, 'charge-wattage', ['value'=>6.1, 'unit'=>'watts'], '2026-10-10T10:01:00Z');
check(value($v, 'ChargeWattage') === 6.1, 'Direct kW handling preserves delivered decimal precision');
foreach (['kW', 'watts', ''] as $unit) {
    $other = vehicle();
    signal($other, 'charge-wattage', ['value'=>6.1, 'unit'=>$unit]);
    check(value($other, 'ChargeWattage') === 6.1, 'Power unit cannot divide the raw kW value: ' . $unit);
}
signal($v, 'charge-wattage', ['value'=>'invalid', 'unit'=>'watts'], '2026-10-10T10:03:00Z');
check(value($v, 'ChargeWattage') === 6.1, 'Invalid power input cannot fabricate a zero value');
$other = vehicle();
signal($other, 'charge-power', ['value'=>8.5, 'unit'=>'watts']);
check(value($other, 'ChargeWattage') === 8.5, 'Legacy charge-power signal is also directly treated as kW');
$form = json_decode($v->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
check(!in_array('ChargePowerInputUnit', array_column($form['elements'], 'name'), true), 'Power detection needs no configuration');
foreach (['charge-wattage', 'charge-power'] as $key) {
    foreach ([[11.9, 'watts', 11.9], [11900, 'watts', 11.9], [6600, '', 6.6], [350, 'W', 350.0],
              [999, 'watts', 999.0], [1000, 'W', 1.0], [1000, 'kW', 1000.0], [0, 'W', 0.0]] as [$raw, $unit, $expected]) {
        $other = vehicle();
        signal($other, $key, ['value' => $raw, 'unit' => $unit]);
        check(value($other, 'ChargeWattage') === $expected, "$key converts $raw $unit to $expected kW");
        $other->ApplyChanges();
        check(value($other, 'ChargeWattage') === $expected, "$key restores $raw $unit correctly from cache");
    }
}

$v = vehicle();
signal($v, 'charge-timetocomplete', ['value'=>1359, 'unit'=>'min'], '2026-10-13T18:53:00Z');
signal($v, 'charge-timetocomplete', ['value'=>1357, 'unit'=>'min'], '2026-10-13T18:52:00Z');
$debug = array_values(array_filter($v->debug, static fn($line) => $line[0] === 'WebhookVehicle/Ladedaten'));
$debug = json_decode(end($debug)[1], true, 512, JSON_THROW_ON_ERROR);
$duration = array_column($debug['variables'], null, 'ident')['ChargeTimeRemainingMinutes'];
check($debug['body']['value'] === 1357 && $debug['olderThanStored'] && (float)$duration['expectedValue'] === 1357.0 && (float)$duration['storedValue'] === 1359.0, 'Charging debug explains why an older 1357-minute signal did not replace 1359 minutes');
check($debug['meta']['oemUpdatedAt'] === '2026-10-13T18:52:00Z' && (float)$debug['storedOEMUpdatedAt'] === (float)strtotime('2026-10-13T18:53:00Z'), 'Charging debug retains both incoming and stored OEM timestamps');
$v = vehicle();
$v->properties['VariableSelection'] = '[{"Ident":"ChargeWattage","Active":false}]';
signal($v, 'charge-wattage', ['value'=>6,'unit'=>'watts']);
$debug = array_values(array_filter($v->debug, static fn($line) => $line[0] === 'WebhookVehicle/Ladedaten'));
$debug = json_decode(end($debug)[1], true, 512, JSON_THROW_ON_ERROR);
check(!$debug['variables'][0]['active'] && $debug['variables'][0]['variableID'] === 0 && $debug['variables'][0]['storedValue'] === null, 'Charging debug distinguishes a disabled power checkbox from a missing API value');
$v = vehicle();
$v->RegisterVariableInteger('ChargeWattage', 'Meine Ladeleistung');
$id = $v->GetIDForIdent('ChargeWattage');
signal($v, 'charge-wattage', ['value'=>6,'unit'=>'watts']);
$debug = array_values(array_filter($v->debug, static fn($line) => $line[0] === 'WebhookVehicle/Ladedaten'));
$debug = json_decode(end($debug)[1], true, 512, JSON_THROW_ON_ERROR);
check($v->GetIDForIdent('ChargeWattage') === $id && $debug['variables'][0]['type'] === VARIABLETYPE_INTEGER && $debug['variables'][0]['expectedType'] === VARIABLETYPE_FLOAT, 'Charging debug identifies a legacy type mismatch without replacing the variable');

// Explicit incompatibility affects the list, not stored vehicle data or checkbox intent.
function signalStatus(SmartcarVehicle $v, string $code, string $status, string $errorCode = '', array $body = [], string $timestamp = '2026-10-10T10:01:00Z', array $meta = []): void
{
    $state = ['value'=>$status];
    if ($errorCode !== '') $state['error'] = ['code'=>$errorCode];
    $v->ProcessWebhookSignals(json_encode(['data'=>['signals'=>[
        ['code'=>$code, 'body'=>$body, 'status'=>$state, 'meta'=>array_replace(['oemUpdatedAt'=>$timestamp], $meta)]
    ]]], JSON_THROW_ON_ERROR));
}
function listed(SmartcarVehicle $v, string $ident): bool
{
    return in_array($ident, array_column(invoke($v, 'BuildVariableSelectionRows'), 'Ident'), true);
}

$v = vehicle();
signal($v, 'location-preciselocation', ['latitude'=>47.0, 'longitude'=>8.0, 'heading'=>187.6]);
$id = $v->GetIDForIdent('Longitude');
$cache = $v->attributes['LastSuccessfulSignalPayloads'];
signalStatus($v, 'location-preciselocation', 'ERROR', 'VEHICLE_NOT_CAPABLE', ['longitude'=>999]);
check(!listed($v, 'Longitude') && !listed($v, 'Latitude') && !listed($v, 'LocationHeading'), 'Explicit incompatibility hides every field of a previously discovered signal');
check($v->GetIDForIdent('Longitude') === $id && value($v, 'Longitude') === 8.0, 'Incompatible response containing data cannot replace an existing ID or value');
check($v->attributes['LastSuccessfulSignalPayloads'] === $cache, 'Incompatible data does not replace successful cached data');
$v->ApplyChanges();
check(!listed($v, 'Longitude') && $v->GetIDForIdent('Longitude') === $id, 'Saving and restoring an older successful cache cannot make an incompatible signal visible again');
signalStatus($v, 'location-preciselocation', 'UNAVAILABLE', '', [], '2026-10-10T10:02:00Z');
check(!listed($v, 'Longitude'), 'Unavailable status cannot undo an explicit incompatibility');
signal($v, 'location-preciselocation', ['longitude'=>8.5], '2026-10-10T10:00:30Z');
check(!listed($v, 'Longitude'), 'An older success cannot undo a newer incompatibility');
signalStatus($v, 'location-preciselocation', 'SUCCESS', '', ['longitude'=>null], '2026-10-10T10:03:00Z');
check(listed($v, 'Longitude'), 'Newer explicit success restores known rows even when the value is null');
signalStatus($v, 'location-preciselocation', 'ERROR', 'VEHICLE_NOT_CAPABLE', [], '2026-10-10T10:02:30Z');
check(listed($v, 'Longitude'), 'An older incompatibility cannot hide a newer successful signal without data');

foreach (['VEHICLE_NOT_CAPABLE', 'SMARTCAR_NOT_CAPABLE', 'PLATFORM_NOT_CAPABLE', 'MAKE_NOT_COMPATIBLE'] as $errorCode) {
    $v = vehicle();
    signal($v, 'tractionbattery-stateofcharge', ['value'=>0]);
    signalStatus($v, 'tractionbattery-stateofcharge', 'ERROR', $errorCode);
    check(!listed($v, 'BatteryLevel') && value($v, 'BatteryLevel') === 0.0, 'Hide explicit compatibility error and preserve zero: ' . $errorCode);
}
foreach ([['UNAVAILABLE',''], ['ERROR','INVALID_DATA'], ['ERROR','RATE_LIMIT'], ['SUCCESS','']] as [$status,$errorCode]) {
    $v = vehicle();
    signal($v, 'charge-ischarging', ['value'=>false]);
    signalStatus($v, 'charge-ischarging', $status, $errorCode, ['value'=>null]);
    check(listed($v, 'IsCharging') && value($v, 'IsCharging') === false, 'Missing or faulty data is not incompatibility: ' . $status . '/' . $errorCode);
}

$v = vehicle();
$v->RegisterVariableFloat('ChargeAmperage', 'Meine Stromstärke', '');
$v->SetValue('ChargeAmperage', 12.5);
$v->ApplyChanges();
check(listed($v, 'ChargeAmperage'), 'Legacy variable is initially listed without a known signal source');
signalStatus($v, 'charge-amperage', 'ERROR', 'VEHICLE_NOT_CAPABLE');
check(!listed($v, 'ChargeAmperage') && value($v, 'ChargeAmperage') === 12.5, 'Explicit incompatibility also hides matching legacy variables while preserving custom values');

$v = vehicle();
signal($v, 'wheel-tires', ['unit'=>'kPa', 'values'=>[['row'=>2, 'column'=>0, 'tirePressure'=>300]]]);
signalStatus($v, 'wheel-tires', 'ERROR', 'VEHICLE_NOT_CAPABLE');
check(!listed($v, 'TireRow2Column0') && value($v, 'TireRow2Column0') === 3.0, 'Dynamic wheel fields are hidden without deleting their readings');

$v = vehicle();
signal($v, 'location-preciselocation', ['latitude'=>47.0, 'longitude'=>8.0]);
$v->properties['VariableSelection'] = '[{"Ident":"Latitude","Active":true},{"Ident":"Longitude","Active":false}]';
$v->ApplyChanges();
signalStatus($v, 'location-preciselocation', 'ERROR', 'VEHICLE_NOT_CAPABLE');
$v->properties['VariableSelection'] = '[]';
$v->ApplyChanges();
check(!$v->GetIDForIdent('Longitude'), 'Saving a form with hidden rows retains their deselection');
signal($v, 'location-preciselocation', ['longitude'=>9.0], '2026-10-10T10:02:00Z');
$rows = array_column(invoke($v, 'BuildVariableSelectionRows'), null, 'Ident');
check(isset($rows['Longitude']) && !$rows['Longitude']['Active'] && !$v->GetIDForIdent('Longitude'), 'Recovered compatibility restores the previous unchecked choice without recreating the variable');
$v->properties['VariableSelection'] = '[{"Ident":"Longitude","Active":true}]';
$v->attributes['LastSuccessfulSignalPayloads'] = '{}';
$v->ApplyChanges();
check($v->GetIDForIdent('Longitude') !== 0 && value($v, 'Longitude') === 0.0, 'A user can still explicitly check and create a recovered empty variable');

foreach (['single','batch'] as $mode) {
    $v = vehicle();
    signal($v, 'charge-amperage', ['value'=>12]);
    $attributes = ['code'=>'charge-amperage', 'body'=>[], 'status'=>['value'=>'ERROR','error'=>['code'=>'VEHICLE_NOT_CAPABLE']]];
    $response = ['attributes'=>$attributes,'meta'=>['oemUpdatedAt'=>'2026-10-10T10:01:00Z']];
    $v->parentResponse = ['success'=>true,'body'=>['data'=>$mode === 'batch' ? [$response] : $response]];
    if ($mode === 'batch') $v->SyncVehicleAccessSignals();
    else $v->FetchSelectedSignals(['charge-amperage']);
    check(!listed($v, 'ChargeAmperage') && value($v, 'ChargeAmperage') === 12.0, 'API pull also hides incompatibility and keeps data: ' . $mode);
}

$v = vehicle();
signalStatus($v, 'charge-amperage', 'ERROR', 'VEHICLE_NOT_CAPABLE');
check(!listed($v, 'ChargeAmperage') && !$v->GetIDForIdent('ChargeAmperage'), 'A new incompatible signal creates neither row nor variable');
invoke($v, 'ApplyVehicleAccessCommands');
check(listed($v, 'CommandChargeStart'), 'Signal incompatibility does not incorrectly remove permission-based commands');

// Unitless charging times retain main's clock format; explicit minute units remain durations.
function clockSignal(SmartcarVehicle $v, mixed $raw, string $timestamp = '2026-10-13T19:23:45Z'): void
{
    $v->ProcessWebhookSignals(json_encode(['data'=>['signals'=>[
        ['code'=>'charge-timetocomplete','body'=>['value'=>$raw], 'status'=>['value'=>'SUCCESS'], 'meta'=>['oemUpdatedAt'=>$timestamp]]
    ]]], JSON_THROW_ON_ERROR));
}
$previousTimezone = date_default_timezone_get();
try {
    date_default_timezone_set('Europe/Zurich');
    $v = vehicle();
    $v->properties['VariableSelection'] = '[{"Ident":"ChargeTimeToComplete","Active":true,"Source":"charge-timetocomplete"},{"Ident":"ChargeTimeRemainingMinutes","Active":true,"Source":"charge-timetocomplete"}]';
    $v->ApplyChanges();
    $clockID = $v->GetIDForIdent('ChargeTimeToComplete');
    $durationID = $v->GetIDForIdent('ChargeTimeRemainingMinutes');
    clockSignal($v, 1360);
    check(value($v, 'ChargeTimeToComplete') === '22:40 Uhr', 'Unitless 1360 again shows main clock 22:40 instead of adding 1360 minutes to the OEM time');
    check(value($v, 'ChargeTimeRemainingMinutes') === 76.25, 'Remaining minutes are derived from the legacy clock and OEM time, not divided by ten');
    check($v->GetIDForIdent('ChargeTimeToComplete') === $clockID && $v->GetIDForIdent('ChargeTimeRemainingMinutes') === $durationID, 'Restoring legacy charging-clock interpretation preserves both variable IDs');
    $v->ApplyChanges();
    check(value($v, 'ChargeTimeToComplete') === '22:40 Uhr' && value($v, 'ChargeTimeRemainingMinutes') === 76.25, 'Restoring the cached legacy clock keeps both displays stable');
    $debug = array_values(array_filter($v->debug, static fn($line) => $line[0] === 'WebhookVehicle/Ladedaten'));
    check(json_decode(end($debug)[1], true)['chargeTimeInterpretation'] === 'clock-as-main', 'Debug makes legacy clock interpretation explicit');
    clockSignal($v, 22.5);
    check(value($v, 'ChargeTimeToComplete') === '22:30 Uhr' && value($v, 'ChargeTimeRemainingMinutes') === 66.25, 'Legacy decimal hours use the same clock conversion as main');
    clockSignal($v, '22,6667');
    check(value($v, 'ChargeTimeToComplete') === '22:40 Uhr', 'Legacy decimal hours accept a comma and round to the main clock minute');
    clockSignal($v, null);
    check(value($v, 'ChargeTimeToComplete') === '22:40 Uhr', 'Missing legacy clock values do not clear a valid display');
    $v = vehicle();
    clockSignal($v, 30, '2026-10-13T21:50:00Z');
    check(value($v, 'ChargeTimeToComplete') === '00:30 Uhr' && value($v, 'ChargeTimeRemainingMinutes') === 40.0, 'A clock after midnight belongs to the next local date');
    $v = vehicle();
    clockSignal($v, 190, '2026-03-29T00:50:00Z');
    check(value($v, 'ChargeTimeToComplete') === '03:10 Uhr' && value($v, 'ChargeTimeRemainingMinutes') === 20.0, 'Clock-derived duration uses timezone rules across daylight-saving changes');
    $v = vehicle();
    signal($v, 'charge-timetocomplete', ['value'=>1360,'unit'=>'min'], '2026-10-13T19:23:45Z');
    check(value($v, 'ChargeTimeRemainingMinutes') === 1360.0 && value($v, 'ChargeTimeToComplete') === '14.10.2026 20:03 Uhr', 'Explicit documented minute units retain actual duration semantics');
    foreach ([true, false, [], -1, 'invalid'] as $invalid) {
        check(invoke($v, 'GetChargeCompletionText', ['value'=>$invalid], []) === null, 'Invalid legacy clock is rejected without inventing a time');
    }
} finally {
    date_default_timezone_set($previousTimezone);
}

// Keep remaining minutes and the former completion-clock display connected.
$completionText = static fn(float $minutes, string $reference = '2026-10-10T10:00:00Z'): string => date('d.m.Y H:i', strtotime($reference) + (int)round($minutes * 60)) . ' Uhr';
$v = vehicle();
$v->RegisterVariableString('ChargeTimeToComplete', 'Fertiggeladen');
$id = $v->GetIDForIdent('ChargeTimeToComplete');
signal($v, 'charge-timetocomplete', ['value'=>1220, 'unit'=>'min']);
check($v->GetIDForIdent('ChargeTimeToComplete') === $id && value($v, 'ChargeTimeToComplete') === $completionText(1220), 'Legacy charge display shows the estimated completion date and clock without replacing its ID');
check(value($v, 'ChargeTimeRemainingMinutes') === 1220.0, 'Canonical remaining minutes stay available');
signal($v, 'charge-timetocomplete', ['value'=>45.5, 'unit'=>'min']);
check(value($v, 'ChargeTimeToComplete') === $completionText(45.5), 'Fractional minutes are not misread as decimal hours');
signal($v, 'charge-timetocomplete', ['value'=>1620, 'unit'=>'min']);
check(value($v, 'ChargeTimeToComplete') === $completionText(1620), 'Completion date follows long durations beyond midnight');
signal($v, 'charge-timetocomplete', ['value'=>null, 'unit'=>'min']);
check(value($v, 'ChargeTimeToComplete') === $completionText(1620), 'Missing duration does not clear the legacy display');
$v->properties['VariableSelection'] = '[{"Ident":"ChargeTimeToComplete","Active":false}]';
$v->ApplyChanges();
signal($v, 'charge-timetocomplete', ['value'=>30, 'unit'=>'min'], '2026-10-10T10:01:00Z');
check(!$v->GetIDForIdent('ChargeTimeToComplete') && value($v, 'ChargeTimeRemainingMinutes') === 30.0, 'Legacy duration display respects deselection');

$v = vehicle();
$v->RegisterVariableString('ChargeEndTime', 'Fertig geladen');
$id = $v->GetIDForIdent('ChargeEndTime');
signal($v, 'charge-timetocomplete', ['value'=>60, 'unit'=>'min']);
check($v->GetIDForIdent('ChargeEndTime') === $id && value($v, 'ChargeEndTime') === $completionText(60), 'The alternate legacy display also receives current duration data');
$v->properties['VariableSelection'] = '[{"Ident":"ChargeEndTime","Active":false},{"Ident":"ChargeTimeToComplete","Active":false}]';
$v->ApplyChanges();
signal($v, 'charge-timetocomplete', ['value'=>30, 'unit'=>'min'], '2026-10-10T10:01:00Z');
check(!$v->GetIDForIdent('ChargeEndTime') && !$v->GetIDForIdent('ChargeTimeToComplete'), 'Both completion displays stay deleted when their checkboxes are disabled');

$v = vehicle();
$v->ProcessWebhookSignals(json_encode(['data'=>['signals'=>[
    ['code'=>'charge-timetocomplete', 'body'=>['value'=>45.5, 'unit'=>'min'], 'status'=>['value'=>'SUCCESS'], 'meta'=>['retrievedAt'=>'2026-10-10T12:00:00Z']]
]]], JSON_THROW_ON_ERROR));
check(value($v, 'ChargeTimeToComplete') === $completionText(45.5, '2026-10-10T12:00:00Z'), 'API retrieval time anchors the completion estimate when OEM time is missing');
$estimate = value($v, 'ChargeTimeToComplete');
$v->ApplyChanges();
check(value($v, 'ChargeTimeToComplete') === $estimate, 'Restoring cache does not move the completion clock forward');
$v = vehicle();
$before = time();
$v->ProcessWebhookSignals(json_encode(['data'=>['signals'=>[
    ['code'=>'charge-timetocomplete', 'body'=>['value'=>60, 'unit'=>'min'], 'status'=>['value'=>'SUCCESS']]
]]], JSON_THROW_ON_ERROR));
$cache = json_decode($v->attributes['LastSuccessfulSignalPayloads'], true);
$receivedAt = $cache['charge-timetocomplete']['meta']['receivedAt'];
check($receivedAt >= $before && $receivedAt <= time(), 'Missing OEM and API times are anchored to a stored reception time');
$estimate = value($v, 'ChargeTimeToComplete');
$v->ApplyChanges();
check(value($v, 'ChargeTimeToComplete') === $estimate, 'Reception-time estimates also remain stable across saves');

$v = vehicle();
signal($v, 'charge-timetocomplete', ['value'=>0, 'unit'=>'min']);
check(value($v, 'ChargeTimeRemainingMinutes') === 0.0 && value($v, 'ChargeTimeToComplete') === $completionText(0), 'Zero duration is a valid estimated completion time');

$v = vehicle();
$v->properties['VariableSelection'] = '[{"Ident":"ChargeTimeToComplete","Active":true,"Source":"charge-timetocomplete"}]';
$v->ApplyChanges();
check(value($v, 'ChargeTimeToComplete') === '', 'Completion display can start empty before the first signal');
$v->properties['VariableSelection'] = '[{"Ident":"ChargeTimeToComplete","Active":false}]';
$v->ApplyChanges();
check(!$v->GetIDForIdent('ChargeTimeToComplete'), 'An empty completion display can also be removed by its checkbox');
$selectionDebug = array_values(array_filter($v->debug, static fn($line) => $line[0] === 'Variables/Auswahl'));
$selectionDebug = json_decode(end($selectionDebug)[1], true);
check($selectionDebug[0]['ident'] === 'ChargeTimeToComplete' && !$selectionDebug[0]['active'] && $selectionDebug[0]['variableID'] === 0, 'Selection debug reports actual checked identifiers and object existence');

$originalTimezone = date_default_timezone_get();
try {
    date_default_timezone_set('Europe/Berlin');
    $v = vehicle();
    signal($v, 'charge-timetocomplete', ['value'=>60, 'unit'=>'min']);
    check(value($v, 'ChargeTimeToComplete') === '10.10.2026 13:00 Uhr' && value($v, 'ChargeTimeRemainingMinutes') === 60.0, 'Completion clock uses the Symcon timezone while minutes stay unchanged');
} finally {
    date_default_timezone_set($originalTimezone);
}

$v = vehicle();
$attributes = ['code'=>'charge-timetocomplete', 'body'=>['value'=>15.5, 'unit'=>'min'], 'status'=>['value'=>'SUCCESS']];
$v->parentResponse = ['success'=>true, 'body'=>['data'=>['attributes'=>$attributes, 'meta'=>['oemUpdatedAt'=>'2026-10-10T12:00:00Z']]]];
check($v->FetchSelectedSignals(['charge-timetocomplete']) && value($v, 'ChargeTimeRemainingMinutes') === 15.5 && value($v, 'ChargeTimeToComplete') === $completionText(15.5, '2026-10-10T12:00:00Z'), 'Targeted pulls update minutes and completion clock using signal metadata');
$v->parentResponse = ['success'=>true, 'body'=>['data'=>[['attributes'=>$attributes, 'meta'=>['oemUpdatedAt'=>'2026-10-10T12:01:00Z']]]]];
check($v->SyncVehicleAccessSignals() && value($v, 'ChargeTimeToComplete') === $completionText(15.5, '2026-10-10T12:01:00Z'), 'Batch pulls update the same completion clock');
signal($v, 'charge-timetocomplete', ['value'=>5, 'unit'=>'min'], '2026-10-10T11:00:00Z');
check(value($v, 'ChargeTimeRemainingMinutes') === 15.5 && value($v, 'ChargeTimeToComplete') === $completionText(15.5, '2026-10-10T12:01:00Z'), 'Older OEM signals cannot overwrite either charge-time display');

// New commands must use the documented verbs, bodies and sc-user-id header.
$calls = [
    'StartCharging'=>[], 'StopCharging'=>[], 'SetChargeLimit'=>[80],
    'OpenChargePort'=>[], 'CloseChargePort'=>[], 'LockDoors'=>[], 'UnlockDoors'=>[],
    'SetNavigationDestination'=>[37.7749,-122.4194],
    'SetDailyChargeSchedule'=>[37.7749,-122.4194,'08:00','10:00'],
    'SetWeeklyChargeSchedule'=>[37.7749,-122.4194,['monday'=>['startTime'=>'08:00','stopTime'=>'10:00'],'wednesday'=>['startTime'=>'08:00','stopTime'=>'10:00'],'friday'=>['startTime'=>'08:00','stopTime'=>'10:00']]],
    'SetWorkweekChargeSchedule'=>[37.7749,-122.4194,['startTime'=>'08:00','stopTime'=>'10:00'],['startTime'=>'10:00','stopTime'=>'12:00']],
    'DeleteChargeSchedule'=>['schedule-test']
];
check(count($fixture['commands']) === 12, 'Current V3 action inventory');
foreach (array_values($calls) as $index=>$arguments) {
    $method = array_keys($calls)[$index];
    $wire = $fixture['commands'][$index];
    $v = vehicle(); $s = splitter();
    $v->parentResponder = fn(string $json): string => $s->ForwardData($json);
    TestTransport::$requests = [];
    TestTransport::$reply = commandResponse(202, 'SUCCESS');
    check($v->$method(...$arguments) === true, 'Command success: ' . $method);
    $request = TestTransport::$requests[0];
    $path = str_replace('{scheduleId}', 'schedule-test', $wire['path']);
    check($request['url'] === 'https://vehicle.api.smartcar.com/v3/vehicles/vehicle-test' . $path && $request['method'] === $wire['method'], 'Command path and verb: ' . $method);
    check(($request['content'] === null ? null : json_decode($request['content'], true)) === $wire['body'], 'Command body: ' . $method);
    check(in_array('sc-user-id: user-test', $request['headers'], true), 'Command user header');
    check($request['timeout'] === 300, 'Separate command timeout');
}

$v = vehicle(); $s = splitter();
$v->parentResponder = fn(string $json): string => $s->ForwardData($json);
foreach ([commandResponse(202, 'FAILURE'), commandResponse(403, 'FAILURE'), ['statusCode'=>202,'headers'=>[],'body'=>'{'], null] as $reply) {
    TestTransport::$reply = $reply; TestTransport::$requests = [];
    check($v->OpenChargePort() === false, 'Command failure or incomplete response is not success');
    check(count(TestTransport::$requests) === 1, 'Failed commands are not automatically retried');
}
TestTransport::$reply = commandResponse(200, 'SUCCESS');
check($v->CloseChargePort() === true, 'HTTP 200 SUCCESS accepted');
$s->properties['CommandTimeout'] = 900;
$v->CloseChargePort();
check(end(TestTransport::$requests)['timeout'] === 900, 'Configured command timeout used');
TestTransport::$reply = ['statusCode'=>200,'headers'=>[],'body'=>'{"data":[]}'];
$s->ApiGetSignals('vehicle-test', 'user-test');
check(end(TestTransport::$requests)['timeout'] === 30, 'Signal reads retain short timeout');
check(invoke($s, 'ExtractStatusCode', ['HTTP/1.1 302 Found','HTTP/1.1 202 Accepted']) === 202, 'Final HTTP status block');

$execution = 'https://vehicle.api.smartcar.com/v3/command-executions/exec_u30M8e5ErKC8wPc5t3uTXw';
$requestMeta = ['meta' => ['requestId' => 'original-request']];
$pending = commandResponse(202, 'PENDING', [
    'lOcAtIoN: ' . $execution,
    'rEtRy-AfTeR: 1',
    'X-Amzn-Requestid: original-request'
]);
TestTransport::$requests = [];
TestTransport::$replies = [
    $pending,
    commandResponse(200, 'PENDING', [], $requestMeta),
    ['statusCode'=>503, 'headers'=>['Retry-After: 1'], 'body'=>''],
    commandResponse(200, 'SUCCESS', [], $requestMeta)
];
check($v->StartCharging(), 'Accepted command waits for its own successful execution');
check(array_column(TestTransport::$requests, 'method') === ['POST', 'GET', 'GET', 'GET'], 'Only execution reads are repeated');
foreach (array_slice(TestTransport::$requests, 1) as $request) {
    check($request['url'] === $execution && !$request['followRedirects'], 'Poll only the Smartcar execution URL');
    check($request['headers'] === ['Authorization: Bearer test-fixture-only', 'Accept: application/json'], 'Poll uses the application token');
}

$schedulePath = '/v3/charge-schedule-executions/exec_u30M8e5ErKC8wPc5t3uTXw';
TestTransport::$requests = [];
TestTransport::$replies = [
    commandResponse(202, 'PENDING', ['Retry-After: 1'], ['links' => ['self' => $schedulePath]] + $requestMeta),
    commandResponse(200, 'SUCCESS', [], $requestMeta)
];
check($v->DeleteChargeSchedule('schedule-test'), 'Schedule deletion polls the charge schedule execution');
check(array_column(TestTransport::$requests, 'method') === ['DELETE', 'GET']
    && TestTransport::$requests[1]['url'] === 'https://vehicle.api.smartcar.com' . $schedulePath, 'Follow the body execution link when Location is absent');

foreach ([
    'failure' => commandResponse(200, 'FAILURE', [], $requestMeta),
    'expiration' => commandResponse(200, 'EXPIRED', [], $requestMeta),
    'newer request' => commandResponse(200, 'SUCCESS', [], ['meta' => ['requestId' => 'new-request']])
] as $outcome => $reply) {
    TestTransport::$requests = [];
    TestTransport::$replies = [$pending, $reply];
    check(!$v->StartCharging(), 'Execution does not succeed after ' . $outcome);
    check(array_column(TestTransport::$requests, 'method') === ['POST', 'GET'], 'Only the original command was submitted after ' . $outcome);
}

foreach ([
    'foreign execution URL' => commandResponse(202, 'PENDING', ['Location: https://example.invalid/v3/command-executions/exec_test']),
    'missing execution URL' => commandResponse(202, 'PENDING'),
    'retry after deadline' => commandResponse(202, 'PENDING', ['Location: ' . $execution, 'Retry-After: 900']),
    'conflicting command' => ['statusCode'=>409, 'headers'=>[], 'body'=>json_encode([
        'errors'=>[['code'=>'OPERATION_IN_PROGRESS', 'meta'=>['blockingOperation'=>['links'=>['self'=>$execution]]]]]
    ])]
] as $outcome => $reply) {
    TestTransport::$requests = [];
    TestTransport::$reply = $reply;
    check(!$v->StartCharging(), 'Command does not succeed after ' . $outcome);
    check(array_column(TestTransport::$requests, 'method') === ['POST'], 'No additional request after ' . $outcome);
}

$businessRuleError = [
    'status' => '409',
    'type' => 'VEHICLE_STATE',
    'code' => 'OEM_BUSINESS_RULE_NOT_MET'
];
$rejectedCharge = ['statusCode' => 409, 'headers' => [], 'body' => json_encode(['errors' => [$businessRuleError]])];
$legacyRejectedCharge = ['statusCode' => 409, 'headers' => [], 'body' => json_encode($businessRuleError)];
$executionFailure = commandResponse(200, 'FAILURE', [], $requestMeta);
$failureBody = json_decode($executionFailure['body'], true);
$failureBody['data']['attributes']['status']['error'] = $businessRuleError;
$executionFailure['body'] = json_encode($failureBody);
$otherConflict = [
    'statusCode' => 409,
    'headers' => [],
    'body' => json_encode(['errors' => [['code' => 'OPERATION_IN_PROGRESS']]])
];

foreach ([
    'BMW start' => ['BMW', 'CommandChargeStart', [$rejectedCharge], true],
    'MINI stop' => [' Mini ', 'CommandChargeStop', [$legacyRejectedCharge], true],
    'async execution' => ['BMW', 'CommandChargeStop', [$pending, $executionFailure], true],
    'cached make' => ['', 'CommandChargeStart', [$rejectedCharge], true],
    'different make' => ['Volkswagen', 'CommandChargeStart', [$rejectedCharge], false],
    'different command' => ['BMW', 'CommandChargePortOpen', [$rejectedCharge], false],
    'different conflict' => ['BMW', 'CommandChargeStop', [$otherConflict], false],
    'different HTTP status' => ['MINI', 'CommandChargeStop', [array_replace($rejectedCharge, ['statusCode' => 403])], false]
] as $case => [$make, $ident, $replies, $expectsHint]) {
    $v = vehicle();
    $v->properties['Make'] = $make;
    if ($case === 'cached make') {
        signal($v, 'vehicleidentification-make', ['value' => 'MINI']);
    }
    invoke($v, 'ApplyVehicleAccessCommands');
    $v->SetValue($ident, true);
    $v->parentResponder = fn(string $json): string => $s->ForwardData($json);
    TestTransport::$requests = [];
    TestTransport::$replies = $replies;

    $message = null;
    try {
        $v->RequestAction($ident, true);
    } catch (RuntimeException $error) {
        $message = $error->getMessage();
    }
    check(is_string($message) && str_contains($message, 'Lademodus „Optimiert“') === $expectsHint, 'Correct charge failure message: ' . $case);
    check(value($v, $ident) === false, 'Failed action resets the switch: ' . $case);
    check(count(array_filter(TestTransport::$requests, static fn(array $request): bool => $request['method'] === 'POST')) === 1,
        'Failed action submits the command once: ' . $case);
}
$v = vehicle();
$v->properties['Make'] = 'BMW';
$v->parentResponder = fn(string $json): string => $s->ForwardData($json);
TestTransport::$reply = $rejectedCharge;
check($v->StartCharging() === false && $v->StopCharging() === false, 'Charging scripts retain the boolean failure result');
TestTransport::$reply = commandResponse(200, 'SUCCESS');
invoke($v, 'ApplyVehicleAccessCommands');
$v->RequestAction('CommandChargeStart', true);
check(value($v, 'CommandChargeStart') === false, 'Successful charging action resets the switch');

$v = vehicle();
$v->properties['Permissions'] = '[]';
check($v->OpenChargePort() === false && $v->parentRequests === [], 'Missing permission prevents action');
foreach ([49, 101] as $percent) rejects(fn()=>$v->SetChargeLimit($percent), 'Charge limit bounds');
foreach (['24:00','08:60','8:00'] as $time) rejects(fn()=>$v->SetDailyChargeSchedule(47,8,$time,'10:00'), 'HH:MM validation');
rejects(fn()=>$v->SetDailyChargeSchedule(91,8,'08:00','10:00'), 'Latitude bounds');
rejects(fn()=>$v->SetWeeklyChargeSchedule(47,8,[]), 'Weekly days cannot be empty');
rejects(fn()=>$v->SetWeeklyChargeSchedule(47,8,['holiday'=>['startTime'=>'08:00','stopTime'=>'10:00']]), 'Unknown weekday rejected');
rejects(fn()=>$v->SetWorkweekChargeSchedule(47,8,['startTime'=>'08:00'],['startTime'=>'08:00','stopTime'=>'10:00']), 'Incomplete window rejected');
rejects(fn()=>$v->DeleteChargeSchedule(''), 'Empty schedule ID rejected');
check($v->parentRequests === [], 'Invalid inputs produce no API request');
rejects(fn()=>$v->SetDailyChargeSchedule(INF,8,'08:00','10:00'), 'Nonfinite coordinates rejected');
rejects(fn()=>$v->SetWeeklyChargeSchedule(47,8,['monday'=>['startTime'=>'08:00','stopTime'=>'10:00','unsupported'=>true]]), 'Unknown window field rejected');
rejects(fn()=>$v->RequestAction('CommandChargeLimit',80.5), 'Fractional UI charge limit rejected');

$v = vehicle();
invoke($v, 'ApplyVehicleAccessCommands');
check(count(invoke($v, 'GetAvailableCommandDefinitions', ['control_charge'])) === 9, 'All charge actions discoverable');
check(isset($v->variables['CommandChargePortOpen'], $v->variables['CommandChargeScheduleDaily'], $v->variables['CommandChargeScheduleDelete']), 'New UI actions registered');
$id = $v->GetIDForIdent('CommandChargeLimit');
check(IPS_GetVariable($id)['VariableType'] === VARIABLETYPE_INTEGER && IPS_GetVariableProfile('SMCAR.ChargeLimit')['ProfileType'] === VARIABLETYPE_INTEGER, 'Charge limit profile type matches');
$v->SetValue('CommandChargeLimit', 80);
$v->parentResponse = ['success'=>false,'statusCode'=>403];
try { $v->RequestAction('CommandChargeLimit', 90); check(false, 'Failed UI action must report failure'); } catch (RuntimeException $error) { check(value($v,'CommandChargeLimit') === 80, 'Failed UI action preserves value'); }
$v->parentResponse = ['success'=>true,'body'=>['data'=>['attributes'=>['status'=>['value'=>'SUCCESS']]]]];
$v->RequestAction('CommandChargeScheduleDaily','{"location":{"latitude":47,"longitude":8},"startTime":"22:00","stopTime":"06:00"}');
check(end($v->parentRequests)['Body']['data']['attributes']['startTime'] === '22:00', 'Overnight schedule through UI');
$v->RequestAction('CommandChargeScheduleWeekly','{"location":{"latitude":47,"longitude":8},"days":{"sunday":{"startTime":"00:00","stopTime":"23:59"}}}');
check(end($v->parentRequests)['Body']['data']['attributes']['days']['sunday']['stopTime'] === '23:59', 'Weekly schedule through UI');
$v->RequestAction('CommandChargeScheduleWorkweek','{"location":{"latitude":47,"longitude":8},"weekdays":{"startTime":"08:00","stopTime":"10:00"},"weekends":{"startTime":"10:00","stopTime":"12:00"}}');
check(end($v->parentRequests)['Path'] === '/charge-schedules/workweek', 'Workweek schedule through UI');
$v->RequestAction('CommandChargeScheduleDelete','schedule/id ?');
check(end($v->parentRequests)['Path'] === '/charge-schedules/schedule%2Fid%20%3F' && end($v->parentRequests)['Method'] === 'DELETE', 'Deletion ID escaped as one path component');
foreach ([50,100] as $percent) {
    $v->SetChargeLimit($percent);
    check(end($v->parentRequests)['Body']['data']['attributes']['percent'] === $percent, 'Charge limit boundary accepted');
}
rejects(fn()=>$v->RequestAction('CommandChargeScheduleWeekly','{'), 'Invalid UI JSON rejected');
rejects(fn()=>$v->RequestAction('CommandChargeScheduleWorkweek','{"location":{"latitude":47,"longitude":8},"weekdays":{},"weekends":{}}'), 'Incomplete UI workweek rejected');
rejects(fn()=>$v->RequestAction('CommandChargeScheduleDaily','{"location":{"latitude":"oops","longitude":8},"startTime":"08:00","stopTime":"10:00"}'), 'Invalid UI coordinates rejected');

$v = vehicle();
$s = splitter();
$v->properties['Permissions'] = '["read_battery"]';
$v->parentResponder = static fn(string $json): string => $s->ForwardData($json);
$batterySignal = 'tractionbattery-nominalcapacity';
$batteryOptions = [
    ['capacity' => 66.5, 'description' => 'Standard'],
    ['capacity' => 75, 'description' => 'Long Range']
];
$batterySignalReply = static fn(array $body): array => [
    'statusCode' => 200,
    'headers' => [],
    'body' => json_encode(['data' => [
        'id' => $batterySignal,
        'attributes' => ['code' => $batterySignal, 'body' => $body, 'status' => ['value' => 'SUCCESS']]
    ]])
];
$settingReply = static fn(float $capacity): array => [
    'statusCode' => 201,
    'headers' => [],
    'body' => json_encode(['data' => [
        'id' => $batterySignal,
        'type' => 'vehicle-setting',
        'attributes' => ['value' => ['capacity' => $capacity, 'unit' => 'kWh'], 'source' => 'APPLICATION']
    ]])
];

signal($v, $batterySignal, ['capacity' => null, 'availableCapacities' => $batteryOptions]);
$form = json_decode($v->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
$panel = array_values(array_filter($form['actions'], static fn(array $action): bool => ($action['caption'] ?? '') === 'Batteriekapazität'))[0];
$fields = array_column($panel['items'], null, 'name');
check(array_column($fields['BatteryCapacityChoice']['options'], 'value') === ['', '66.5', '75']
    && $fields['BatteryCapacityChoice']['enabled'], 'Vehicle form offers live options even without a current capacity');
check($fields['SetBatteryCapacityChoice']['onClick'] === 'echo SMCARV_SetNominalBatteryCapacity($id, (float)$BatteryCapacityChoice);'
    && array_column($v->parentRequests, 'Command') === ['GetWebhookOverview'], 'Opening the form binds the action and uses cached capacity options');

TestTransport::$requests = [];
TestTransport::$replies = [
    $settingReply(66.5),
    $batterySignalReply(['capacity' => 66.5, 'source' => 'APPLICATION', 'availableCapacities' => $batteryOptions])
];
check($v->SetNominalBatteryCapacity(66.5) === 'Smartcar meldet jetzt 66,5 kWh.', 'Vehicle confirms the saved decimal capacity after reading the signal');
check(value($v, 'BatteryCapacity') === 66.5 && value($v, 'BatteryCapacitySource') === 'APPLICATION', 'Readback updates the existing capacity and source variables');
check(array_column(TestTransport::$requests, 'method') === ['POST', 'GET'], 'Setting sends one POST followed by the signal read');
[$write, $read] = TestTransport::$requests;
check($write['url'] === 'https://vehicle.api.smartcar.com/v3/vehicles/vehicle-test/settings/' . $batterySignal
    && $read['url'] === 'https://vehicle.api.smartcar.com/v3/vehicles/vehicle-test/signals/' . $batterySignal, 'Setting and read use the documented V3 paths');
check(in_array('sc-user-id: user-test', $write['headers'], true)
    && in_array('Authorization: Bearer test-fixture-only', $write['headers'], true)
    && json_decode($write['content'], true) === ['data' => ['attributes' => ['capacity' => 66.5]]], 'Setting passes the user header, token and numeric JSON to Smartcar');
check(str_contains($v->formFields['BatteryCapacityStatus']['caption'], '66,5 kWh'), 'Successful readback updates the open configuration');

TestTransport::$requests = [];
TestTransport::$reply = ['statusCode' => 422, 'headers' => [], 'body' => json_encode([
    'errors' => [['code' => 'SETTING_NOT_SUPPORTED', 'detail' => 'There are fewer than two available capacities.']]
])];
check(str_contains($v->SetNominalBatteryCapacity(75), 'fewer than two') && value($v, 'BatteryCapacity') === 66.5, 'Rejected change returns the Smartcar reason and preserves the current signal');
check(array_column(TestTransport::$requests, 'method') === ['POST'], 'Rejected changes are not retried or read back');

TestTransport::$requests = [];
TestTransport::$replies = [$settingReply(75), null];
check(str_contains($v->SetNominalBatteryCapacity(75), 'gespeichert') && value($v, 'BatteryCapacity') === 66.5,
    'After a failed readback a successful write is reported without changing the cached signal');
check(array_column(TestTransport::$requests, 'method') === ['POST', 'GET'], 'A readback failure never repeats the write');

TestTransport::$requests = [];
foreach ([0.0, -1.0, INF, NAN] as $invalidCapacity) {
    check(str_contains($v->SetNominalBatteryCapacity($invalidCapacity), 'positive Zahl'), 'Invalid capacity is rejected locally');
}
$baseRequest = ['DataID' => '{7C6B5A4F-3E2D-4C1B-9A8F-0E7D6C5B4A3F}', 'Command' => 'SetNominalBatteryCapacity', 'VehicleID' => 'vehicle-test'];
foreach ([['UserID' => 'user-test', 'Capacity' => '75'], ['UserID' => '', 'Capacity' => 75]] as $invalidRequest) {
    $invalid = json_decode($s->ForwardData(json_encode($baseRequest + $invalidRequest)), true);
    check(($invalid['success'] ?? true) === false, 'Splitter refuses invalid capacity or user ID');
}
check(TestTransport::$requests === [], 'Invalid settings never reach the provider');

TestTransport::$replies = [
    $batterySignalReply(['capacity' => 66.5, 'availableCapacities' => [['capacity' => 66.5]]]),
    ['statusCode' => 200, 'headers' => [], 'body' => '{"data":{"attributes":{"mode":"live"}}}']
];
check($v->RefreshBatteryCapacityOptions() === '' && !$v->formFields['SetBatteryCapacityChoice']['enabled'],
    'A live vehicle with a single option cannot submit a change through the form');
check($v->formFields['BatteryCapacityChoice']['visible'] && !$v->formFields['SimulatedBatteryCapacity']['visible'],
    'A live vehicle shows the selector');

TestTransport::$replies = [
    null,
    ['statusCode' => 200, 'headers' => [], 'body' => '{"data":{"attributes":{"mode":"simulated"}}}']
];
check($v->RefreshBatteryCapacityOptions() === '' && $v->formFields['SimulatedBatteryCapacity']['visible']
    && !$v->formFields['BatteryCapacityChoice']['visible'], 'The simulator accepts numeric input even without a list of options');
TestTransport::$replies = [$settingReply(123.45), $batterySignalReply(['capacity' => 123.45, 'source' => 'APPLICATION'])];
check($v->SetNominalBatteryCapacity(123.45) === 'Smartcar meldet jetzt 123,45 kWh.' && value($v, 'BatteryCapacity') === 123.45,
    'A simulated capacity outside the cached list can be set and read back');

// A late signal must not replace current values when OEM timestamps are unavailable.
$v = vehicle();
$orderedSignal = static function (SmartcarVehicle $vehicle, int $value, array $meta, ?int $sequence): void {
    $vehicle->ProcessWebhookSignals(json_encode([
        'vehicleId' => 'vehicle-test',
        'meta' => ['sequence' => $sequence],
        'data' => ['signals' => [[
            'code' => 'tractionbattery-stateofcharge',
            'body' => ['value' => $value],
            'meta' => $meta
        ]]]
    ], JSON_THROW_ON_ERROR));
};
$orderedSignal($v, 60, ['retrievedAt' => '2026-10-10T10:02:00Z'], 3);
$orderedSignal($v, 55, ['retrievedAt' => '2026-10-10T10:01:00Z'], 2);
check(value($v, 'BatteryLevel') === 60.0, 'An older retrieval does not override a signal without OEM time');
$orderedSignal($v, 54, [], 2);
check(value($v, 'BatteryLevel') === 60.0, 'Webhook sequence protects signals without comparable timestamps');

signal($v, 'tractionbattery-nominalcapacity', ['capacity' => 75, 'source' => 'APPLICATION']);
signal($v, 'tractionbattery-nominalcapacity', ['capacity' => null], '2026-10-10T10:02:00Z');
$capacity = invoke($v, 'ReadBatteryCapacitySignal');
check(array_key_exists('capacity', $capacity) && $capacity['capacity'] === null && !isset($capacity['source']),
    'Explicit null clears current nominal capacity and its source in the cache');
check(value($v, 'BatteryCapacity') === 75.0
    && IPS_GetObject($v->GetIDForIdent('BatteryCapacity'))['ObjectName'] === 'Batteriekapazität (kein aktueller Wert)',
    'Unavailable capacity keeps the last numeric entry and identifies it as stale');
signal($v, 'tractionbattery-nominalcapacity', ['capacity' => 72, 'source' => 'APPLICATION'], '2026-10-10T10:03:00Z');
check(value($v, 'BatteryCapacity') === 72.0
    && IPS_GetObject($v->GetIDForIdent('BatteryCapacity'))['ObjectName'] === 'Batteriekapazität',
    'A fresh nominal capacity removes the stale marker');

$s = splitter();
$connection = static fn(string $id, string $vehicleId, string $userId, array $permissions = []): array => [
    'id' => $id,
    'attributes' => ['vehicle' => ['mode' => 'live'], 'permissions' => $permissions],
    'relationships' => [
        'vehicle' => ['data' => ['id' => $vehicleId]],
        'user' => ['data' => ['id' => $userId]]
    ]
];
$reply = static fn(array $body, int $status = 200): array => [
    'statusCode' => $status, 'headers' => [], 'body' => json_encode($body, JSON_THROW_ON_ERROR)
];
TestTransport::$requests = [];
TestTransport::$replies = [
    $reply(['data' => [$connection('conn-1', 'vehicle-test', 'user-test')], 'links' => ['next' => '/connections?page[number]=2']]),
    $reply(['data' => [$connection('conn-2', 'vehicle-other', 'user-test')], 'links' => ['next' => null]])
];
check(array_column($s->LoadConnections(), 'connectionId') === ['conn-1', 'conn-2'], 'The configurator receives vehicle connections from all pages');
check(str_contains(TestTransport::$requests[1]['url'], 'page%5Bnumber%5D=2'), 'The next page uses the documented page number');

$s->properties['ApplicationID'] = 'application-test';
$s->attributes['RedirectURI'] = 'https://example.invalid/hook/smartcar';
$stateFromUrl = static function (string $url): string {
    parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
    return $params['state'];
};
$state = $stateFromUrl($s->BuildConnectURL('live', ''));
$context = invoke($s, 'ConsumeConnectState', $state);
check(($context['vehicleId'] ?? null) === '' && ($context['expires'] ?? 0) > time(), 'A generated Connect state can be consumed');
check(invoke($s, 'ConsumeConnectState', $state) === null, 'A Connect state can only be consumed once');
$expired = $stateFromUrl($s->BuildConnectURL('live', ''));
$states = json_decode($s->attributes['PendingConnectStates'], true);
$states[$expired]['expires'] = time() - 1;
$s->attributes['PendingConnectStates'] = json_encode($states);
check(invoke($s, 'ConsumeConnectState', $expired) === null, 'An expired Connect link is rejected');

$instances[910] = ['ConnectionID' => $s->InstanceID, 'VehicleID' => 'vehicle-test', 'UserID' => 'user-test', 'Permissions' => '[]'];
$state = $stateFromUrl($s->BuildReauthURL('vehicle-test', ''));
TestTransport::$replies = [$reply(['data' => [$connection('conn-1', 'vehicle-test', 'user-test', ['control_charge'])]])];
TestTransport::$requests = [];
$_GET = ['vehicle_id' => 'vehicle-test', 'state' => $state];
ob_start();
invoke($s, 'HandleConnectRedirect');
$callback = ob_get_clean();
check(str_contains($callback, 'aktualisiert') && http_response_code() === 200 && IPS_GetProperty(910, 'Permissions') === '["control_charge"]'
    && $instances[910]['applied'], 'A valid targeted reauthorization applies new permissions to its vehicle instance');
check(array_column(TestTransport::$requests, 'method') === ['GET']
    && str_contains(TestTransport::$requests[0]['url'], 'filter%5BvehicleId%5D=vehicle-test'), 'Reauthorization uses the scoped connection list and leaves subscriptions active');
$_GET = [];

$s->properties['ManagementToken'] = 'fixture-signing-key';
$announcement = json_encode([
    'eventType' => 'VEHICLE_STATE',
    'data' => ['vehicle' => ['id' => 'vehicle-test'], 'user' => ['id' => 'user-test'], 'triggers' => [['type' => 'FIRST_DELIVERY']]],
    'meta' => ['sequence' => 10]
], JSON_THROW_ON_ERROR);
TestTransport::$requests = [];
ob_start();
invoke($s, 'HandleWebhookPost', $announcement);
$reject = ob_get_clean();
check($reject === 'Unauthorized' && http_response_code() === 401 && TestTransport::$requests === [],
    'Unsigned requests are rejected before processing');

$_SERVER['HTTP_SC_SIGNATURE'] = hash_hmac('sha256', $announcement, 'fixture-signing-key');
TestTransport::$requests = [];
ob_start();
invoke($s, 'HandleWebhookPost', $announcement);
$ack = ob_get_clean();
check($ack === 'ok' && $s->timerIntervals['ConnectionRefreshTimer'] === 1000 && TestTransport::$requests === [],
    'The first authenticated event is acknowledged before any connection requests');
check(end($deliveries) === 910, 'Authenticated vehicle events reach the corresponding child');
$verify = json_encode(['eventType' => 'VERIFY', 'data' => ['challenge' => 'fixture-challenge']], JSON_THROW_ON_ERROR);
$_SERVER['HTTP_SC_SIGNATURE'] = hash_hmac('sha256', $verify, 'fixture-signing-key');
ob_start();
invoke($s, 'HandleWebhookPost', $verify);
$verification = json_decode(ob_get_clean(), true);
check(http_response_code() === 200 && $verification['challenge'] === hash_hmac('sha256', 'fixture-challenge', 'fixture-signing-key'),
    'A signed verification event still receives the documented challenge response');
unset($_SERVER['HTTP_SC_SIGNATURE']);

TestTransport::$requests = [];
TestTransport::$replies = [$reply(['data' => [['id' => 'subscription-test']]])];
$result = json_decode($s->ForwardData(json_encode([
    'Command' => 'ReloadWebhook', 'VehicleID' => 'vehicle-test', 'UserID' => 'user-test', 'WebhookID' => 'hook-test'
], JSON_THROW_ON_ERROR)), true);
check($result['success'] && array_column(TestTransport::$requests, 'method') === ['GET'],
    'Refreshing an active subscription performs no destructive request');

$s->properties['ClientID'] = 'fixture-client';
$s->properties['ClientSecret'] = 'fixture-secret';
$token = 'fixture-access-token';
TestTransport::$replies = [$reply(['access_token' => $token, 'expires_in' => 3600])];
check($s->RequestApplicationAccessToken() && $s->attributes['ApplicationAccessToken'] === $token
    && !str_contains(json_encode($s->debug), $token), 'Token refresh stores the token without logging it');

echo "$checks checks passed; 93 official signal examples and 12 command contracts exercised. No live API calls.\n";
