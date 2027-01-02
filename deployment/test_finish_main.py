"""Actual fresh-MAIN finish order with isolated options and command/network stubs."""
import json
import pathlib
import tempfile
import types
import unittest
from unittest import mock

import finish_main


class FinishMain(unittest.TestCase):
    def exercise(self, provided=False, gate_error=False):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            (root / '.install-options.json').write_text(json.dumps({'role': 'main', 'server_ip': '8.8.8.8', 'tls_cert': 'existing-public.crt' if provided else ''}))
            events = []

            class PublicTLS:
                def __init__(self, actual_root, ip):
                    self.actual_root, self.ip = actual_root, ip
                def setup(self):
                    self_test.assertEqual(self.actual_root, root)
                    self_test.assertEqual(self.ip, '8.8.8.8')
                    events.append('public_tls')

            def activation_setup(actual_root):
                self.assertEqual(actual_root, root)
                events.append('activation_http')
                if gate_error:
                    raise ValueError('OWNED_GATE_SETUP_FAILED')

            class Context:
                def load_verify_locations(self, cafile):
                    self_test.assertEqual(cafile, str(root / 'tls/server.crt'))
                    events.append('load_ca')

            response = mock.MagicMock()
            response.__enter__.return_value = response
            response.status = 200
            client = mock.Mock()
            def open_readiness(url, timeout):
                self.assertEqual((url, timeout), ('https://8.8.8.8/owned-ready', 5))
                events.append('verified_https_request')
                return response
            client.open.side_effect = open_readiness
            self_test = self
            modules = {'main_ip_tls': types.SimpleNamespace(PublicMainIPTLS=PublicTLS), 'setup_activation_http': types.SimpleNamespace(setup=activation_setup)}
            with mock.patch.dict('sys.modules', modules), mock.patch.object(finish_main, 'ROOT', root), mock.patch.object(finish_main.shutil, 'which', return_value=None), mock.patch.object(finish_main.ssl, 'create_default_context', side_effect=lambda: (events.append('strict_tls_context') or Context())), mock.patch.object(finish_main.urllib.request, 'build_opener', return_value=client), mock.patch.object(finish_main, 'readiness_path', return_value='/owned-ready'), mock.patch.object(finish_main, 'verify_response', side_effect=lambda actual_root, actual_response: events.append('verify_response')), mock.patch.object(finish_main.subprocess, 'run') as process:
                if gate_error:
                    with self.assertRaisesRegex(ValueError, 'OWNED_GATE_SETUP_FAILED'):
                        finish_main.main()
                else:
                    finish_main.main()
                process.assert_not_called()
            return events

    def test_public_ip_tls_then_activation_gate_before_verified_readiness(self):
        self.assertEqual(self.exercise(), ['public_tls', 'activation_http', 'strict_tls_context', 'load_ca', 'verified_https_request', 'verify_response'])

    def test_provided_certificate_still_configures_activation_http_before_readiness(self):
        self.assertEqual(self.exercise(provided=True), ['activation_http', 'strict_tls_context', 'load_ca', 'verified_https_request', 'verify_response'])

    def test_gate_failure_stops_before_https_readiness_without_running_real_commands(self):
        self.assertEqual(self.exercise(gate_error=True), ['public_tls', 'activation_http'])


if __name__ == '__main__':
    unittest.main()
