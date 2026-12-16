"""Submit an XLSX through the buyer's normal route form on a disposable DB."""
import io
import json
import os
from pathlib import Path
import re
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from xml.sax.saxutils import escape
import zipfile


def workbook(extra_rows=()):
    headers = ["lead_id", "form_id", "Source", "Name", "Phone number", "ad_id", "Ad account"]
    rows = [
        headers,
        ["7715740789908865001", "7714724138950328001", "Paid", "Fixture", "+27 123 456 789", "1883568916466913", "7654256692209008661"],
        ["7715740789908865002", "7714724138950328002", "Paid", "Other", "+27123456789", "", ""],
        ["7715740789908865003", "7714724138950328001", "Test", "Test", "+27123456789", "", ""],
        ["7715740789908865004", "7714724138950328001", "Paid", "Damaged ID", "+27123456789", "", ""],
        *extra_rows,
    ]
    stream = io.BytesIO()
    xmlns = "http://schemas.openxmlformats.org/spreadsheetml/2006/main"
    with zipfile.ZipFile(stream, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr("xl/workbook.xml",
                   f'<workbook xmlns="{xmlns}" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                   '<sheets><sheet name="lead_generation" r:id="rId1"/></sheets></workbook>')
        z.writestr("xl/_rels/workbook.xml.rels",
                   '<Relationships><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>')
        sheet = [f'<worksheet xmlns="{xmlns}"><sheetData>']
        for n, items in enumerate(rows, 1):
            sheet.append(f'<row r="{n}">')
            for i, value in enumerate(items):
                address = f"{chr(65+i)}{n}"
                if n == 5 and i == 0:
                    sheet.append(f'<c r="{address}" t="n"><v>{value}</v></c>')
                else:
                    sheet.append(f'<c r="{address}" t="inlineStr"><is><t>{escape(value)}</t></is></c>')
            sheet.append("</row>")
        z.writestr("xl/worksheets/sheet1.xml", "".join(sheet) + "</sheetData></worksheet>")
    return stream.getvalue()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


action = Path(__file__).with_name("action.php")
with tempfile.TemporaryDirectory() as work:
    env = dict(os.environ, BRIDGE_DATA=work, BRIDGE_URL="https://bridge.example.com",
               BRIDGE_ADMIN_PASSWORD="fixture-admin-password-123")
    subprocess.run(["php", action, "init"], env=env, check=True, capture_output=True)
    seed = """define('BRIDGE_TEST',true);require $argv[1];tiktokIntakeSchema();
    foreach(['buyer-a','buyer-b'] as $owner){
      sql('INSERT INTO users VALUES(?,?,?,?,?,?,?)',[$owner,$owner,$owner,password_hash('fixture-password-123',PASSWORD_DEFAULT),'buyer',1,'epoch']);
    }
    saveEntity('tracker','tracker',['name'=>'Fixture tracker','version'=>'v2','click_url'=>'https://example.invalid/click','api_key'=>'fake']);
    saveEntity('partner','partner',['name'=>'Fixture partner','type'=>'lemonad','token'=>'fake']);
    foreach(['route-a'=>'buyer-a','route-again'=>'buyer-a','foreign'=>'buyer-b'] as $id=>$owner){
      saveEntity($id,'route',['name'=>$id,'buyer'=>$owner,'tracker'=>'tracker','partner'=>'partner',
          'campaign_key'=>'campaign','offer_id'=>'offer','active'=>true,'secret'=>str_repeat('a',64),'tokens'=>defaultTokens()]);
      sql('UPDATE entities SET owner=? WHERE id=?',[$owner,$id]);
    }"""
    subprocess.run(["php", "-r", seed, action], env=env, check=True, capture_output=True)
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(action.parent)],
                              env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    opener = urllib.request.build_opener(NoRedirect)
    session = {}

    def request(path="", data=None, content_type=None):
        headers = {"Cookie": session.get("cookie", "")}
        if content_type:
            headers["Content-Type"] = content_type
        req = urllib.request.Request(f"http://127.0.0.1:{port}/action.php{path}", data=data, headers=headers)
        try:
            response = opener.open(req, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            if response.headers.get("Set-Cookie"):
                session["cookie"] = response.headers["Set-Cookie"].split(";", 1)[0]
            text = response.read().decode()
            if token := re.search(r'name="csrf" value="([^"]+)"', text):
                session["csrf"] = token[1]
            if response.status == 303:
                return request(response.headers["Location"].removeprefix("/action.php"))
            return response.status, text

    def upload(route, form=""):
        boundary = "ManualFixtureBoundary"
        body = b""
        for key, value in {"csrf": session["csrf"], "op": "manual_import_xlsx", "id": route, "manual_form_id": form}.items():
            body += f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode()
        body += (f'--{boundary}\r\nContent-Disposition: form-data; name="manual_xlsx"; filename="export.xlsx"\r\n'
                 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet\r\n\r\n').encode()
        body += file + f"\r\n--{boundary}--\r\n".encode()
        return request(f"?page=route&edit={route}", body, f"multipart/form-data; boundary={boundary}")

    try:
        for attempt in range(50):
            try:
                request("?health=1")
                break
            except urllib.error.URLError:
                time.sleep(0.1)
        request()
        request(data=urllib.parse.urlencode({"op": "login", "csrf": session["csrf"], "login": "buyer-a",
                 "password": "fixture-password-123"}).encode(), content_type="application/x-www-form-urlencoded")
        file = workbook()
        assert "несколько форм" in upload("route-a")[1]
        db = sqlite3.connect(Path(work) / "bridge.sqlite")
        assert db.execute("SELECT COUNT(*) FROM leads").fetchone()[0] == 0
        form = "7714724138950328001"
        other_form = "7714724138950328002"
        with db:
            db.executemany(
                "INSERT INTO tiktok_sources(app,owner,advertiser,form,library,route,name_field,phone_field,state) "
                "VALUES ('fixture-app',? ,? ,? ,'',? ,'name','phone','active')",
                [("buyer-a", "111", form, "route-a"), ("buyer-b", "222", other_form, "foreign")],
            )
        assert upload("foreign", form)[0] == 404
        result = upload("route-a")[1]
        for message in ["В очереди: 1", "Другие формы: 1", "Тестовые: 1", "С ошибками: 1"]:
            assert message in result, message
        with db:
            db.execute("INSERT INTO tiktok_sources(app,owner,advertiser,form,library,route,name_field,phone_field,state) "
                       "VALUES ('fixture-app','buyer-a','333',?,'','route-a','name','phone','active')", (other_form,))
        assert "несколько форм" in upload("route-a")[1]
        assert "Уже в журнале: 1" in upload("route-again", form)[1]
        assert db.execute("SELECT external_id,route,state FROM leads").fetchall() == [
            ("7715740789908865001", "route-a", "queued")]
        assert 'Ручное закидывание</span>' in request("?page=leads")[1]
        payload = subprocess.check_output(["php", "-r", """define('BRIDGE_TEST',true);require $argv[1];
            echo json_encode(unseal(sql('SELECT payload FROM leads')->fetchColumn()));""", action], env=env)
        payload = json.loads(payload)
        assert payload["phone"] == "+27123456789" and payload["advertiser_id"] == "7654256692209008661"
        assert db.execute("SELECT COUNT(*) FROM audit WHERE event=? AND subject=?",
                          ("manual_import_xlsx_rejected_select_form", "route-a")).fetchone()[0] == 2
        file = workbook([str(7715740789908865100 + index), form, "Paid", "Fixture", "+27123456789"]
                        for index in range(38))
        assert "В очереди: 38" in upload("route-a", form)[1]
        assert db.execute("SELECT COUNT(*) FROM leads WHERE route='route-a' AND state='queued'").fetchone()[0] == 39
        print("PASS manual XLSX: buyer-only upload, Form ID selection, safe IDs, cross-route dedup, test skip, journal source")
    finally:
        server.terminate()
        server.wait(timeout=10)
