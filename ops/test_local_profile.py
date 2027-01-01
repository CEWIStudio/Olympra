import importlib.util
import io
import json
import os
from pathlib import Path
import tempfile
import tarfile
import unittest
from unittest.mock import patch

source = Path(__file__).resolve().parents[1] / 'portal/resources/provisioning/local-profile.py'
if not source.exists():
    source = Path('/app/resources/provisioning/local-profile.py')
spec = importlib.util.spec_from_file_location('profiles', source)
host = importlib.util.module_from_spec(spec)
spec.loader.exec_module(host)


class LocalProfileTest(unittest.TestCase):
    def enterContext(self, manager):
        value = manager.__enter__()
        self.addCleanup(manager.__exit__, None, None, None)
        return value

    def setUp(self):
        self.old = self.current = 'a' * 40
        self.new = 'b' * 40
        self.updates = []
        self.profile = dict(project='org/app', application='app', port=20003,
                            services={'web':'local/web'}, checks={'/':200}, headers={})
        self.request = dict(self.profile, previous=self.old)
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.addCleanup(os.chdir, os.getcwd())
        root = Path(self.temp.name)
        self.directory = root / 'project1'
        self.directory.mkdir(mode=0o700)
        for f in ('profile.json', '.env', 'docker-compose.yaml'):
            (self.directory / f).write_text(json.dumps(self.profile))
        self.enterContext(patch.object(host, 'ROOT', root))
        self.enterContext(patch.object(host.subprocess, 'run', self.docker))
        self.http = self.enterContext(patch.object(host.http.client, 'HTTPConnection')).return_value
        self.http.getresponse.return_value.status = 200
        self.mount = 'profiles'

    def docker(self, args, **kw):
        sha = kw['env'].get('OLYMPRA_REVISION', self.current)
        if args[1] == 'ps':
            return type('Result', (), {'stdout':'container1'})
        if args[1] == 'inspect':
            data = [dict(Config=dict(Image='local/web:'+sha, Env=[], Labels={
                'com.docker.compose.service':'web', 'com.docker.compose.project':'project1'}),
                State=dict(Status='running'), Image=sha, HostConfig=dict(PortBindings={'80':[dict(HostPort='20003')]}),
                Mounts=[dict(Type='volume',Name='profiles',Destination='/data',RW=True)])]
        elif args[1] == 'image':
            rev = args[-1].split(':')[-1]
            data = [dict(Id=rev, Config=dict(Labels={'org.opencontainers.image.revision':rev}))]
        elif 'config' in args:
            data = dict(services=dict(web=dict(image='local/web:'+sha,
                        volumes=[dict(type='volume',source='data',target='/data')])),
                        volumes=dict(data=dict(name=self.mount)))
        else:
            self.assertEqual(args[-5:], ['up','--no-build','--pull','never','-d'])
            self.updates.append(sha)
            self.current = sha
            data = {}
        return type('Result', (), {'stdout':json.dumps(data)})

    def apply(self):
        with patch.object(host.sys, 'stdin', io.StringIO(json.dumps(self.request))):
            return host.main('apply', 'project1', self.new)

    @unittest.skipUnless(os.getuid() == 0, 'Root-owned fixture in isolated container')
    def test_parallel_readers_exclude_updates(self):
        with (self.directory / 'profile.json').open() as reader:
            host.fcntl.flock(reader, host.fcntl.LOCK_SH)
            with patch.object(host.sys, 'stdin', io.StringIO(json.dumps(self.request))):
                self.assertEqual(host.main('inspect', 'project1', self.old)['commit'], self.old)
            with self.assertRaises(BlockingIOError):
                self.apply()
        self.assertFalse(self.updates)

    @unittest.skipUnless(os.getuid() == 0, 'Root-owned fixture in isolated container')
    def test_apply_and_idempotent_retry(self):
        self.assertEqual(self.apply()['commit'], self.new)
        self.assertEqual(self.apply()['commit'], self.new)
        self.assertEqual(self.updates, [self.new])

    @unittest.skipUnless(os.getuid() == 0, 'Root-owned fixture in isolated container')
    def test_stale_and_wrong_target(self):
        for key, value in [('previous', 'c'*40), ('port', 8080)]:
            self.request = dict(self.profile, previous=self.old)
            self.request[key] = value
            with self.assertRaises(ValueError):
                self.apply()
        self.assertFalse(self.updates)

    @unittest.skipUnless(os.getuid() == 0, 'Root-owned fixture in isolated container')
    def test_unhealthy_rolls_back(self):
        from types import SimpleNamespace
        self.http.getresponse.side_effect = [SimpleNamespace(status=c) for c in (200, 503, 200)]
        with patch.object(host.time, 'monotonic', side_effect=[0,71,72]):
            with self.assertRaises(ValueError):
                self.apply()
        self.assertEqual(self.updates, [self.new, self.old])
        self.assertFalse((self.directory / 'pending.json').exists())

    def test_wrong_volume_rejected(self):
        self.mount = 'wrong'
        with self.assertRaises(ValueError):
            host.deploy('project1', self.profile, self.new, {'web':[('profiles','/data',True)]})
        self.assertFalse(self.updates)

    def test_partial_build_never_tags_or_updates(self):
        source = io.BytesIO()
        with tarfile.open(fileobj=source, mode='w:gz') as archive:
            data = b'FROM scratch'
            member = tarfile.TarInfo('repo/Dockerfile')
            member.size = len(data)
            archive.addfile(member, io.BytesIO(data))
        source.seek(0)
        self.profile['services']['api'] = 'local/api'
        ident = 'sha256:' + 'd'*64
        events = []
        def fake(args, **kw):
            events.append(args[1])
            if args[1] == 'image':
                if args[-1] != ident:
                    raise host.subprocess.CalledProcessError(1, args)
                labels = {'org.opencontainers.image.revision':self.new}
                return type('Image', (), {'stdout':json.dumps([dict(Id=ident,Config=dict(Labels=labels))])})
            if events.count('build') == 2:
                raise host.subprocess.CalledProcessError(1, args)
            return type('Result', (), {'stdout':ident.encode()})
        with patch.object(host.subprocess, 'run', fake):
            with self.assertRaises(host.subprocess.CalledProcessError):
                host.build(self.profile, self.new, source, False)
        self.assertEqual(events.count('build'), 2)
        self.assertNotIn('tag', events)
        self.assertNotIn('compose', events)

    def test_rejects_archive_escape(self):
        source = io.BytesIO()
        with tarfile.open(fileobj=source, mode='w:gz') as archive:
            archive.addfile(tarfile.TarInfo('repo/../outside'))
        source.seek(0)
        with self.assertRaises(ValueError):
            host.source_tree(source, self.directory)

    def test_build_rejects_changed_inputs(self):
        root = self.directory
        (root / 'Dockerfile').write_text('FROM scratch AS maps\nFROM scratch AS app\n')
        (root / 'tiles').write_text('original')
        layer = dict(inputs=['tiles'], boundary='FROM scratch AS app', image='local/web:'+self.old,
                     revision=self.old, source='/saved', destination='/tiles', stage='maps')
        layer['digest'] = host.layer_digest(root, (root / 'Dockerfile').read_bytes(), layer)
        (root / 'tiles').write_text('changed')
        with self.assertRaises(host.ChangedInputs):
            host.recipe(root, {'reuse':layer})

        (root / 'tiles').write_text('original')
        (root / 'Dockerfile').write_text('FROM scratch AS maps\nRUN false\nFROM scratch AS app\n')
        with self.assertRaises(host.ChangedInputs):
            host.recipe(root, {'reuse':layer})

    def test_layer_tracks_copied_files_including_new_scripts(self):
        root = self.directory
        layer = dict(inputs=['*.mjs', 'package*.json'], boundary='FROM scratch')
        (root / 'build.mjs').write_text('v1')
        digest = host.layer_digest(root, b'FROM scratch', layer)
        (root / 'README.md').write_text('documentation')
        self.assertEqual(digest, host.layer_digest(root, b'FROM scratch', layer))
        (root / 'new.mjs').write_text('v2')
        self.assertNotEqual(digest, host.layer_digest(root, b'FROM scratch', layer))
