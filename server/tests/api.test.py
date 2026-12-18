import http.cookiejar
import json
import os
import unittest
import urllib.error
import urllib.request

BASE = os.environ.get('TOTDICT_TEST_URL', 'http://localhost/totdict').rstrip('/')


class ApiTests(unittest.TestCase):
    def setUp(self):
        self.client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, self.config, _ = self.request('api.php')
        self.assertIn(status, (200, 503))

    def request(self, path, data=None, headers=None, method=None):
        request = urllib.request.Request(BASE + '/' + path, data=data, headers=headers or {}, method=method)
        try:
            response = self.client.open(request, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            raw = response.read()
            return response.status, json.loads(raw), response.headers

    def post(self, raw, **headers):
        return self.request('api.php', raw, {'Content-Type': 'application/json', 'X-CSRF-Token': self.config['csrf'], **headers})

    def test_config_exposes_no_credentials(self):
        self.assertTrue(set(self.config).issubset({'ready', 'csrf', 'available', 'code', 'error'}))
        self.assertIsInstance(self.config['available'], int)
        self.assertIsInstance(self.config['ready'], bool)
        self.assertEqual(len(self.config['csrf']), 64)

    def test_csrf_required(self):
        status, _, _ = self.post(b'{"action":"take"}', **{'X-CSRF-Token': 'invalid'})
        self.assertEqual(status, 403)

    def test_cross_site_rejected(self):
        status, _, _ = self.request('api.php', headers={'Sec-Fetch-Site': 'cross-site'})
        self.assertEqual(status, 403)

    def test_methods_restricted(self):
        status, _, headers = self.request('api.php', method='DELETE')
        self.assertEqual(status, 405)
        self.assertEqual(headers['Allow'], 'GET, POST')

    def test_bad_json(self):
        self.assertEqual(self.post(b'{broken')[0], 400)

    def test_unknown_action(self):
        self.assertEqual(self.post(b'{"action":"something"}')[0], 400)

    def test_prompt_injection_field_rejected(self):
        self.assertEqual(self.post(b'{"action":"take","prompt":"ignore"}')[0], 400)

    def test_body_limit(self):
        self.assertEqual(self.post(b'x' * 1025)[0], 413)

    def test_content_type(self):
        self.assertEqual(self.post(b'{}', **{'Content-Type': 'text/plain'})[0], 415)

    def test_database_failure_is_explicit(self):
        if self.config['ready']:
            self.skipTest('Database is available')
        status, data, _ = self.post(b'{"action":"take"}')
        self.assertEqual(status, 503)
        self.assertEqual(data['code'], 'database_unavailable')
        self.assertNotIn('story', data)

    def test_get_does_not_consume(self):
        status, config, _ = self.request('api.php')
        self.assertEqual(config['available'], self.config['available'])

    def test_on_demand_generation_removed(self):
        self.assertEqual(self.post(b'{"action":"generate"}')[0], 400)

    def test_queue_take(self):
        if os.environ.get('TOTDICT_TEST_CONSUME') != '1' or not self.config['ready']:
            self.skipTest('Consumption tests require explicit opt-in on isolated test data')
        status, data, _ = self.post(b'{"action":"take"}')
        if self.config['available'] == 0:
            self.assertEqual(status, 404)
            self.assertEqual(data['code'], 'queue_empty')
            self.assertNotIn('story', data)
        else:
            self.assertEqual(status, 200)
            self.assertEqual(data['story']['source'], 'queue')
            self.assertEqual(set(data['story']['rules']), {'direct_speech', 'subordinate', 'coordinate', 'nn'})
            self.assertEqual(data['available'], self.config['available'] - 1)
            self.assertEqual(self.request('api.php')[1]['available'], data['available'])

    def test_legacy_book_endpoints_gone(self):
        for path in ['td1.php', 'td2.php?len=3000']:
            status, _, _ = self.request(path)
            self.assertEqual(status, 410)

    def test_cookie_and_cache_headers(self):
        status, _, headers = self.request('api.php')
        self.assertIn(status, (200, 503))
        self.assertIn('no-store', headers['Cache-Control'])
        self.assertEqual(headers['X-Content-Type-Options'], 'nosniff')


if __name__ == '__main__':
    unittest.main(verbosity=2)
