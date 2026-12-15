import { Terminal } from '@xterm/xterm';
import '@xterm/xterm/css/xterm.css';

export function attachTerminal(container, send, close) {
  const term = new Terminal({
    cols: 80, rows: 24, scrollback: 1000, fontSize: 13, cursorBlink: true,
    theme: {background:'#0b131c', foreground:'#edf3f7', cursor:'#79e0c5'},
  });
  term.open(container);
  term.focus();
  let pending = '', busy = false, disposed = false, timer;
  const encode = text => btoa(String.fromCharCode(...new TextEncoder().encode(text)));
  async function exchange() {
    if (busy || disposed) return;
    clearTimeout(timer);
    busy = true;
    const part = pending.slice(0, 2048);
    pending = pending.slice(part.length);
    try {
      const reply = await send(part ? {input:encode(part)} : {});
      if (disposed) return;
      if (reply.closed) return close('Shell gesloten. Controleer of de container /bin/sh bevat.');
      if (reply.output) term.write(Uint8Array.from(atob(reply.output), c => c.charCodeAt(0)));
      timer = setTimeout(exchange, pending || reply.output ? 110 : 850);
    } catch (error) {
      if (!disposed) close(error.message);
    } finally {
      busy = false;
    }
  }
  term.onData(data => {
    if (pending.length + data.length > 32768) return close('Invoer te groot. De shell is gesloten.');
    pending += data;
    clearTimeout(timer);
    timer = setTimeout(exchange, 30);
  });
  exchange();
  return () => {
    disposed = true;
    clearTimeout(timer);
    term.dispose();
  };
}
