import os
import unittest
from unittest.mock import patch
from app import password_hash, verify_password, sign, read_session, new_session, valid_url, project_fields, csrf_ok

class Core(unittest.TestCase):
    def test_password(self):
        stored = password_hash("example-password-long")
        self.assertTrue(verify_password("example-password-long", stored))
        self.assertFalse(verify_password("incorrect", stored))
    def test_session(self):
        with patch.dict(os.environ, {"CONTROL_SESSION_SECRET":"s"*64, "CONTROL_PASSWORD_HASH":"test"}):
            session = new_session(True)
            token = sign(session)
            self.assertEqual(read_session(token), session)
            self.assertIsNone(read_session(token+"x"))
            self.assertTrue(csrf_ok(session, {"csrf":session["csrf"]}))
            self.assertFalse(csrf_ok(session, {"csrf":"wrong"}))
    def test_url(self):
        self.assertEqual(valid_url("https://khaib.ru/"),"https://khaib.ru/")
        for bad in ["javascript:alert(1)","https://user:pass@example.com","https://","https://example.com:bad"]:
            with self.assertRaises(ValueError):
                valid_url(bad)
    def test_project(self):
        form = {"name":"KHAIB","kind":"site","status":"development","url":"https://khaib.ru/","repo":"dagxam/khaib"}
        self.assertEqual(project_fields(form)[0],"KHAIB")
        with self.assertRaises(ValueError):
            project_fields({**form,"repo":"https://example.com"})
if __name__ == "__main__":
    unittest.main()
