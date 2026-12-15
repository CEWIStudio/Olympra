import {build} from 'esbuild';
import {copyFile} from 'node:fs/promises';

const pkg = 'node_modules/monaco-editor';
const outdir = '../../public/js';
const options = {bundle:true, minify:true, format:'esm', outdir, legalComments:'inline'};
// Monaco also ships a vendored sanitizer. An npm override alone misses that copy.
const sanitizer = {
  name: 'monaco-sanitizer',
  setup(builder) {
    builder.onResolve({filter:/^\.\/dompurify\/dompurify\.js$/}, () =>
      builder.resolve('dompurify', {kind:'import-statement', resolveDir:process.cwd()}));
  },
};
const result = await build({...options, entryPoints:['code.js'], loader:{'.ttf':'dataurl'},
  plugins:[sanitizer], metafile:true});
const inputs = Object.keys(result.metafile.inputs);
if (!inputs.some(path=>path.startsWith('node_modules/dompurify/dist/')) ||
    inputs.some(path=>path.includes('/browser/dompurify/'))) {
  throw new Error('Controleer de DOMPurify-koppeling in de Monaco-bundel.');
}
await build({...options, entryPoints:{'code-worker':pkg+'/esm/vs/editor/editor.worker.js'}});
await copyFile(pkg+'/LICENSE',outdir+'/code.LICENSE.txt');
await copyFile(pkg+'/ThirdPartyNotices.txt',outdir+'/code.ThirdPartyNotices.txt');
