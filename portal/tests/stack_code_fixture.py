"""Run as root only in a disposable, offline test container from the portal directory."""
import os, runpy, tempfile
read=runpy.run_path("resources/provisioning/stack-code.py",init_globals=runpy.run_path("resources/provisioning/stack-shell-target.py"))['browse']
assert os.path.exists('/.dockerenv') and os.getuid() == 0
os.chdir(tempfile.mkdtemp())
os.makedirs('app/src')
os.makedirs('app/data')
for name in ['src/index.js','src/.env','secret.py','credentials.js','data/file.ts','binary.js','big.js','outside.js']:
    open('app/'+name,'wb').write(b'\x00' if name=='binary.js' else b'a'*270000 if name=='big.js' else b'hello')
os.symlink('src','app/link')
os.symlink('outside.js','app/src/link.js')
os.chroot('.')
app={'Config':{'WorkingDir':'/app'},'Mounts':[{'Destination':'/app/data'}]}
assert read(app,'src/index.js')=={'content':'hello'}
assert read(app,'src')['entries']==[{'name':'index.js','type':'file'}]
for path in ['src/.env','data/file.ts','link/index.js','src/link.js','../outside.js','/app/outside.js','credentials.js','secret.py','binary.js','big.js']:
    try: read(app,path)
    except (OSError,SystemExit):continue
    raise AssertionError(path)
print('read, listing and 10 denials OK')
