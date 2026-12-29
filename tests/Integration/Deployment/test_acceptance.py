import unittest

from acceptance import AcceptanceError, Client, ORIGIN, csrf, redirect, status


class AcceptanceContractTest(unittest.TestCase):
    def test_extracts_only_one_consistent_csrf_token(self):
        token = "a" * 40
        form = f'<input type="hidden" name="_token" value="{token}">'
        self.assertEqual(csrf((form + form).encode()), token)
        with self.assertRaises(AcceptanceError):
            csrf((form + form.replace(token, "b" * 40)).encode())
        for html in (b"", b'<input name="_token" value="short">'):
            with self.subTest(html=html), self.assertRaises(AcceptanceError):
                csrf(html)

    def test_rejects_unexpected_status_or_missing_security_headers(self):
        headers = {"x-content-type-options": "nosniff", "cache-control": "private, no-store"}
        self.assertEqual(status((200, headers, b"fixture"), 200), b"fixture")
        with self.assertRaises(AcceptanceError):
            status((500, headers, b""), 200)
        with self.assertRaises(AcceptanceError):
            status((200, {"x-content-type-options": "nosniff"}, b""), 200)
        with self.assertRaises(AcceptanceError):
            status((200, {"cache-control": "no-store"}, b""), 200)

    def test_redirect_requires_the_exact_approved_destination(self):
        headers = {"x-content-type-options": "nosniff", "cache-control": "private, no-store"}
        redirect((302, {**headers, "location": ORIGIN + "/login"}, b""), "/login")
        for target in ("/login", "https://foreign.example.test/login", ORIGIN + "/login?unexpected=1"):
            with self.subTest(target=target), self.assertRaises(AcceptanceError):
                redirect((302, {**headers, "location": target}, b""), "/login")

    def test_client_cannot_request_an_absolute_or_network_path(self):
        for target in ("https://foreign.example.test/login", "//foreign.example.test/login"):
            with self.subTest(target=target), self.assertRaises(AcceptanceError):
                Client(1).request("GET", target)


if __name__ == "__main__":
    unittest.main()
