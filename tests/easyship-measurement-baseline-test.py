"""Characterize the legacy Easyship parcel request without any provider connection.

This is a known-gap receipt, not approval of the fixed-size carton for real
shipments. A future explicitly verified packing implementation must deliberately
replace these baseline expectations and retain the original-quote evidence.
"""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import json
import os
import subprocess
import tempfile
import threading

ROOT = Path(__file__).resolve().parents[1]
CALLS = []


class SyntheticProvider(BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers['Content-Length']))
        CALLS.append((self.path, json.loads(body), self.headers.get('Authorization')))
        if self.path == '/fixture/rates':
            response = {'rates': [{
                'courier_service': {'id': 'fixture-service', 'name': 'Fixture Ground'},
                'shipment_charge_total': 7.85, 'currency': 'USD',
                'min_delivery_time': 2, 'max_delivery_time': 4,
            }]}
        elif self.path == '/fixture/shipments':
            response = {'shipment': {
                'easyship_shipment_id': 'fixture-shipment',
                'tracking_number': 'FIXTURE-ONLY',
                'label_url': None,
            }}
        else:
            self.send_error(404)
            return
        encoded = json.dumps(response).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(encoded)))
        self.end_headers()
        self.wfile.write(encoded)

    def log_message(self, *_args):
        pass


PHP = r"""<?php
require $argv[1];
$client = new \FAS\Integrations\EasyShipAPI(['easyship' => [
    'api_key' => 'fixture-not-a-credential', 'platform_name' => 'fixture-only',
]]);
if (parse_url($argv[2], PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Fixture endpoint must be loopback');
}
// The legacy class writes to a root log; the privacy-hardened class does not.
$properties = ['apiUrl' => $argv[2], 'maxRetries' => 1];
if (property_exists($client, 'logFile')) {
    $properties['logFile'] = $argv[3];
}
foreach ($properties as $name => $value) {
    $p = new ReflectionProperty($client, $name);
    $p->setValue($client, $value);
}
$warehouse = [
    'address_line1' => '1 Fixture Origin', 'city' => 'Fixture City',
    'state' => 'OR', 'postal_code' => '97000', 'country_code' => 'US',
];
$destination = [
    'address1' => '2 Fixture Destination', 'city' => 'Fixture City',
    'state' => 'WA', 'zip' => '98000', 'country' => 'US',
    'name' => 'Fixture Person', 'email' => 'customer@example.invalid',
];
$small = [[
    'name' => 'Fixture Compact Part', 'sku' => 'FIX-S', 'price' => 15.0,
    'quantity' => 1, 'weight' => 2, 'length' => 3, 'width' => 4, 'height' => 5,
]];
$large = [[
    'name' => 'Fixture Awkward Part', 'sku' => 'FIX-L', 'price' => 15.0,
    'quantity' => 1, 'weight' => 2, 'length' => 24, 'width' => 12, 'height' => 8,
]];
$mixed = $small;
$mixed[0]['quantity'] = 2;
$mixed[] = $large[0];
$smallQuote = $client->getShippingRates($small, $destination, $warehouse);
$largeQuote = $client->getShippingRates($large, $destination, $warehouse);
$mixedQuote = $client->getShippingRates($mixed, $destination, $warehouse);
// Mock only: the reflected endpoint is loopback and never purchases a label.
$mockLabel = $client->createShipment('FIXTURE-ONLY', $mixed, $destination, 'fixture-service');
echo json_encode([$smallQuote, $largeQuote, $mixedQuote, $mockLabel], JSON_THROW_ON_ERROR);
"""

with tempfile.TemporaryDirectory(prefix='fas-easyship-measurements-') as temporary:
    scratch = Path(temporary)
    runner = scratch / 'fixture.php'
    runner.write_text(PHP)
    with ThreadingHTTPServer(('127.0.0.1', 0), SyntheticProvider) as server:
        worker = threading.Thread(target=server.serve_forever, daemon=True)
        worker.start()
        try:
            result = subprocess.run([
                'php', str(runner), str(ROOT/'src/integrations/EasyShipAPI.php'),
                f'http://127.0.0.1:{server.server_port}/fixture', str(scratch/'fixture.log'),
            ], env={'PATH': os.environ['PATH'], 'NO_PROXY': '127.0.0.1', 'no_proxy': '127.0.0.1'},
                capture_output=True, text=True, check=True, timeout=15)
        finally:
            server.shutdown()
            worker.join(timeout=5)
    outputs = json.loads(result.stdout)
    assert [path for path, _, _ in CALLS] == ['/fixture/rates'] * 3 + ['/fixture/shipments']
    assert all(auth == 'Bearer fixture-not-a-credential' for _, _, auth in CALLS)
    payloads = [body for _, body, _ in CALLS]
    expected_box = {'length': 10, 'width': 10, 'height': 10}
    assert all(len(body['parcels']) == 1 and body['parcels'][0]['box'] == expected_box for body in payloads), (
        'Known legacy carton behavior changed; update the reviewed measurements receipt and verified-packing acceptance.'
    )
    assert [body['parcels'][0]['total_actual_weight'] for body in payloads] == [2, 2, 6, 6]
    assert [item['quantity'] for item in payloads[2]['parcels'][0]['items']] == [2, 1]
    assert payloads[2]['parcels'] == payloads[3]['parcels']
    assert all(body['shipping_settings']['units'] == {'weight': 'lb', 'dimensions': 'in'} for body in payloads[:3])
    assert payloads[3]['selected_courier_id'] == 'fixture-service'
    assert all(quote[0]['courier_id'] == 'fixture-service' and quote[0]['total_charge'] == 7.85 for quote in outputs[:3])
    assert outputs[3] == {
        'success': True, 'shipment_id': 'fixture-shipment',
        'tracking_number': 'FIXTURE-ONLY', 'label_url': None,
    }
    print(json.dumps({
        'passed': True, 'scope': 'Known legacy carton gap, actual Easyship request code, synthetic loopback only',
        'requests': 4, 'dimensions': expected_box, 'weights': [2, 2, 6, 6],
        'mock_rate': 7.85, 'provider_traffic': False, 'real_label_or_purchase': False,
    }))
