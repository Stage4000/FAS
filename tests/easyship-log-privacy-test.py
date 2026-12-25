"""Exercise actual Easyship request code against a loopback-only synthetic provider."""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import json
import os
import shutil
import socket
import subprocess
import tempfile
import threading

ROOT = Path(__file__).resolve().parents[1]
CALLS = []
RATE = {
    'courier_service': {'id': 'fixture-service', 'name': 'Fixture Ground'},
    'shipment_charge_total': 7.85, 'currency': 'USD',
}
PRIVATE_MARKERS = (
    'fixture-credential-private', 'Fixture Origin Private', 'Fixture Destination Private',
    'Fixture Customer Private', 'customer-private@example.invalid',
    'fixture-phone-private', 'fixture-provider-response-private',
    'fixture-tracking-private', 'fixture-label-url-private',
    'Fixture Item Private', 'fixture-sku-private',
)
SCENARIOS = [
    ('/rates', 200, {'rates': [RATE, {'message': PRIVATE_MARKERS[6]}]}),
    ('/rates', 400, {'message': PRIVATE_MARKERS[6], 'errors': [PRIVATE_MARKERS[4]]}),
    ('/rates', 503, {'message': PRIVATE_MARKERS[6]}),
    ('/rates', 200, {'rates': [RATE]}),
    ('/rates', 503, {'message': PRIVATE_MARKERS[6]}),
    ('/rates', 503, {'message': PRIVATE_MARKERS[6]}),
    ('/shipments', 200, {'shipment': {'easyship_shipment_id': 'fixture-shipment',
        'tracking_number': PRIVATE_MARKERS[7], 'label_url': PRIVATE_MARKERS[8]}}),
    ('/shipments', 422, {'message': PRIVATE_MARKERS[6]}),
    ('/rates', None, None),  # Force a real loopback cURL transport error.
]


class FixtureProvider(BaseHTTPRequestHandler):
    def do_POST(self):
        raw = self.rfile.read(int(self.headers['Content-Length']))
        body = json.loads(raw)
        index = len(CALLS)
        CALLS.append((self.path, body, self.headers.get('Authorization')))
        if index >= len(SCENARIOS):
            self.send_error(404)
            return
        expected, status, result = SCENARIOS[index]
        if self.path != '/fixture' + expected:
            self.send_error(404)
            return
        if status is None:
            self.connection.shutdown(socket.SHUT_RDWR)
            self.connection.close()
            return
        encoded = json.dumps(result).encode()
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(encoded)))
        self.end_headers()
        self.wfile.write(encoded)

    def log_message(self, *_args):
        pass


PHP = r"""<?php
require $argv[1];
$url = $argv[2];
if (parse_url($url, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Fixture must use loopback');
}
$client = new \FAS\Integrations\EasyShipAPI(['easyship' => [
    'api_key' => 'fixture-credential-private', 'platform_name' => 'fixture-only',
]]);
foreach (['apiUrl' => $url, 'maxRetries' => 2] as $property => $value) {
    (new ReflectionProperty($client, $property))->setValue($client, $value);
}
$origin = [
    'address_line1' => 'Fixture Origin Private', 'city' => 'Fixture City',
    'state' => 'OR', 'postal_code' => '97000', 'country_code' => 'US',
];
$destination = [
    'address1' => 'Fixture Destination Private', 'city' => 'Fixture City',
    'state' => 'WA', 'zip' => '98000', 'country' => 'US',
    'name' => 'Fixture Customer Private', 'email' => 'customer-private@example.invalid',
    'phone' => 'fixture-phone-private',
];
$items = [[
    'name' => 'Fixture Item Private', 'sku' => 'fixture-sku-private',
    'price' => 15.0, 'quantity' => 1, 'weight' => 2,
]];
$results = [];
for ($i = 0; $i < 4; $i++) {
    $results[] = $client->getShippingRates($items, $destination, $origin);
}
$results[] = $client->createShipment('FIXTURE-ONLY', $items, $destination, 'fixture-service');
$results[] = $client->createShipment('FIXTURE-ONLY', $items, $destination, 'fixture-service');
(new ReflectionProperty($client, 'maxRetries'))->setValue($client, 1);
$results[] = $client->getShippingRates($items, $destination, $origin);
echo json_encode($results, JSON_THROW_ON_ERROR);
"""

with tempfile.TemporaryDirectory(prefix='fas-easyship-log-privacy-') as temp:
    scratch = Path(temp)
    # Copy only the tested class, not runtime config/credentials or existing logs.
    source = scratch / 'src/integrations/EasyShipAPI.php'
    source.parent.mkdir(parents=True)
    shutil.copy2(ROOT/'src/integrations/EasyShipAPI.php', source)
    historical = scratch/'log.txt'
    sentinel = b'Historical synthetic application log; preserve byte-for-byte.\n'
    historical.write_bytes(sentinel)
    php_log = scratch/'php-error.log'
    runner = scratch/'fixture.php'
    runner.write_text(PHP)
    with ThreadingHTTPServer(('127.0.0.1', 0), FixtureProvider) as server:
        worker = threading.Thread(target=server.serve_forever, daemon=True)
        worker.start()
        try:
            result = subprocess.run([
                'php', '-d', 'log_errors=1', '-d', f'error_log={php_log}',
                str(runner), str(source), f'http://127.0.0.1:{server.server_port}/fixture',
            ], env={'PATH': os.environ['PATH'], 'NO_PROXY': '127.0.0.1', 'no_proxy': '127.0.0.1'},
                capture_output=True, text=True, check=True, timeout=20)
        finally:
            server.shutdown()
            worker.join(timeout=5)
    outputs = json.loads(result.stdout)
    assert len(CALLS) == len(SCENARIOS)
    assert [entry[0] for entry in CALLS] == ['/fixture'+scenario[0] for scenario in SCENARIOS]
    assert all(auth == 'Bearer '+PRIVATE_MARKERS[0] for _, _, auth in CALLS)
    assert CALLS[0][1]['destination_address']['line_1'] == PRIVATE_MARKERS[2]
    assert CALLS[6][1]['destination_address']['contact_email'] == PRIVATE_MARKERS[4]
    assert outputs[0][0]['total_charge'] == 7.85 and outputs[2][0]['courier_id'] == 'fixture-service'
    assert outputs[1] is None and outputs[3] is None and outputs[6] is None
    assert outputs[4]['success'] and outputs[4]['tracking_number'] == PRIVATE_MARKERS[7]
    assert outputs[5] == {'success': False, 'error': PRIVATE_MARKERS[6]}, 'Existing provider error returned to caller'
    assert historical.read_bytes() == sentinel, 'Easyship must not append raw diagnostics to the old root log'
    assert php_log.is_file(), 'Useful request diagnostics still produced'
    diagnostic = php_log.read_text()
    for marker in PRIVATE_MARKERS:
        assert marker not in diagnostic and marker not in result.stderr, 'Private data reached diagnostics'
    records = [
        json.loads(line.split('EasyShip request ', 1)[1])
        for line in diagnostic.splitlines() if 'EasyShip request {' in line
    ]
    assert {record['event'] for record in records} == {'request', 'response', 'client_error', 'retry', 'failed'}
    assert {record['method'] for record in records} == {'POST'}
    assert {record['endpoint'] for record in records} == {'/rates', '/shipments'}
    assert {record['http_status'] for record in records if 'http_status' in record} == {0, 200, 400, 422, 503}
    assert any(r['event'] == 'retry' and r['attempt'] == 1 and r['http_status'] == 503 for r in records)
    assert any(r['event'] == 'failed' and r['attempt'] == 2 and r['http_status'] == 503 for r in records)
    assert any(r['event'] == 'failed' and r['failure'] == 'transport_error' for r in records)
    assert all(set(record) <= {'event', 'method', 'endpoint', 'attempt', 'http_status', 'failure'} for record in records)

rules = (ROOT/'.htaccess').read_text()
deny = r'RewriteRule ^log\.txt(?:/|$) - [F,L,NC]'
assert rules.count(deny) == 1
assert rules.index(deny) < rules.index('RewriteCond %{REQUEST_FILENAME} -f')
print(json.dumps({'passed': True, 'mock_requests': len(CALLS), 'bounded_diagnostic_records': len(records),
    'legacy_log_unchanged': True, 'provider_traffic': False, 'real_label_or_purchase': False}))
