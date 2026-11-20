import json
import os
import pathlib
from http.server import BaseHTTPRequestHandler, HTTPServer

DATA = pathlib.Path('/data')
DATA.mkdir(exist_ok=True)


class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path == '/health':
            result = {'status': 'ok'}
        else:
            file = DATA / 'visits.txt'
            visits = int(file.read_text()) + 1 if file.exists() else 1
            file.write_text(str(visits))
            result = {'greeting': os.environ.get('GREETING', 'Hello from Olympra'), 'visits': visits}
        body = json.dumps(result).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)


HTTPServer(('0.0.0.0', 8080), Handler).serve_forever()
