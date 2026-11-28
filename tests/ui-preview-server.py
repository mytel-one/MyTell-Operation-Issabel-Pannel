"""Loopback-only static preview with Issabel's module asset path aliases."""
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import argparse

ROOT = Path(__file__).resolve().parents[1]

class Handler(SimpleHTTPRequestHandler):
    def translate_path(self, path):
        for prefix in ('/modules/control_panel/', '/artifacts/ui/modules/control_panel/',
                       '/modules/control_panel_en/', '/artifacts/ui/modules/control_panel_en/'):
            if path.startswith(prefix):
                path = '/control_panel_en/' + path[len(prefix):]
                break
        return super().translate_path(path)

if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--port', type=int, default=18764)
    args = parser.parse_args()
    handler = lambda *a, **kw: Handler(*a, directory=str(ROOT), **kw)
    ThreadingHTTPServer(('127.0.0.1', args.port), handler).serve_forever()
