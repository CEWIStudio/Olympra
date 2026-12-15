import {build} from 'esbuild';
import {copyFile} from 'node:fs/promises';

const pkg = 'node_modules/monaco-editor';
const outdir = '../../public/js';
const options = {bundle:true, minify:true, format:'esm', outdir, legalComments:'inline'};
await build({...options, entryPoints:['code.js'], loader:{'.ttf':'dataurl'}});
await build({...options, entryPoints:{'code-worker':pkg+'/esm/vs/editor/editor.worker.js'}});
await copyFile(pkg+'/LICENSE',outdir+'/code.LICENSE.txt');
await copyFile(pkg+'/ThirdPartyNotices.txt',outdir+'/code.ThirdPartyNotices.txt');
