import {editor} from 'monaco-editor/esm/vs/editor/editor.api.js';
import 'monaco-editor/esm/vs/editor/contrib/find/browser/findController.js';
import 'monaco-editor/esm/vs/basic-languages/javascript/javascript.contribution.js';
import 'monaco-editor/esm/vs/basic-languages/typescript/typescript.contribution.js';
import 'monaco-editor/esm/vs/basic-languages/php/php.contribution.js';
import 'monaco-editor/esm/vs/basic-languages/python/python.contribution.js';
import 'monaco-editor/esm/vs/basic-languages/html/html.contribution.js';
import 'monaco-editor/esm/vs/basic-languages/css/css.contribution.js';
import 'monaco-editor/esm/vs/basic-languages/go/go.contribution.js';
import 'monaco-editor/esm/vs/basic-languages/shell/shell.contribution.js';
import 'monaco-editor/esm/vs/basic-languages/markdown/markdown.contribution.js';

self.MonacoEnvironment = {
  getWorker: () => new Worker(new URL('./code-worker.js', import.meta.url), {type:'module'}),
};

export function showCode(container, path, text) {
  const ext = path.split('.').pop().toLowerCase();
  const language = {js:'javascript',mjs:'javascript',cjs:'javascript',jsx:'javascript',
    ts:'typescript',tsx:'typescript',py:'python',md:'markdown',sh:'shell',vue:'html',svelte:'html'}[ext] || ext;
  const view = editor.create(container, {
    value:text, language, readOnly:true, domReadOnly:true, theme:'vs-dark', ariaLabel:path+' (alleen lezen)',
    automaticLayout:true, minimap:{enabled:false}, links:false, contextmenu:false, fontSize:13,
    lineNumbersMinChars:3, glyphMargin:false, folding:false, scrollBeyondLastLine:false,
    padding:{top:10}, wordWrap:'bounded', wordWrapColumn:140, tabIndex:0, tabFocusMode:true,
  });
  return {
    refresh(value) { if (view.getValue() !== value) {
      const state = view.saveViewState();
      view.setValue(value);
      view.restoreViewState(state);
    }},
    dispose() { view.dispose(); },
  };
}
