"""Appended to stack-shell-target.py by Olympra. Never forward raw WAHA responses."""
import base64

if sys.argv[2:] not in (['waha-zakelijk', 'qr'], ['waha-prive', 'qr']):
    sys.exit(1)
container = resolve_target(sys.argv[1], sys.argv[2])
if not re.fullmatch(r'devlikeapro/waha@sha256:[0-9a-f]{64}', container['Config']['Image']):
    sys.exit(1)

reader = """
(async () => {
  const read = async path => {
    const response = await fetch('http://127.0.0.1:3000/api/' + path, {
      headers: {'X-Api-Key': process.env.WAHA_API_KEY}, redirect: 'error',
      signal: AbortSignal.timeout(2200)
    });
    if (!response.ok) throw Error();
    return response;
  };
  const {status} = await (await read('sessions/default')).json();
  const result = {status};
  if (status === 'SCAN_QR_CODE') {
    const qr = await read('default/auth/qr');
    if (qr.headers.get('content-type') !== 'image/png') throw Error();
    result.png = Buffer.from(await qr.arrayBuffer()).toString('base64');
  }
  console.log(JSON.stringify(result));
})().catch(() => process.exit(1));
"""
result = json.loads(docker('exec', container['Id'], 'node', '-e', reader))
status = result.get('status')
if status not in ('WORKING', 'STARTING', 'SCAN_QR_CODE', 'STOPPED', 'FAILED'):
    sys.exit(1)
output = {'status': status}
if status == 'SCAN_QR_CODE':
    png = result.get('png', '')
    if len(png) > 131072 or not png.startswith('iVBORw0KGgo'):
        sys.exit(1)
    base64.b64decode(png, validate=True)
    output['png'] = png
print(json.dumps(output))
