// The server's own error output for the browser test (accessibility.cjs; its self-check
// is server-logs-check.cjs): when a page answers 500 or more, when a PHP server stops on its
// own, when a run fails or when it is interrupted, the run says why, from the install's own
// logs, before the throwaway data folder is removed.
//
// What it keeps, for the one throwaway install of a run (app.cjs):
//   - each event: the time, the method, the address (path and query), the status, the
//     worker and its server's port, the page state being checked and the run's part
//     (--shard), or which server stopped and how;
//   - at once, in the run's output (so it can be read in the GitHub Actions log, where each
//     is also an error annotation): for each of the first 5 server errors, what the app's log (storage/logs) gained since the last
//     excerpt, up to 60 lines (and 8,000 characters), and the last 12 lines of that
//     server's own output (its "Accepted" and "Closing" lines, and the files it served
//     with a 2xx or 3xx status, left out); later events get one line each, up to 50;
//   - at the end (collect()), in the logs folder: the full copies of every file under the
//     install's storage/logs and of each server's output (server-<n>.log), what-happened.txt
//     (the events and the files) and events.json. The folder is
//     --logs=<folder> of the browser test, by default <the report folder>/server-logs.
//
// What is redacted, in everything printed and copied (redact() below): the Cookie,
// Set-Cookie and Authorization headers' values; the value of anything whose name holds
// session, token, password, passphrase, secret, signature, remember, app_key or api_key
// (laravel_session, XSRF-TOKEN, _token, remember_web_*, password_confirmation...), as
// name=value, 'name' => value or "name": value; password hashes ($2y$..., $argon2id$...);
// the app's encrypted values (eyJpdiI6...); APP_KEY-style keys (base64:...); and every run
// of 40 or more letters and digits that mixes upper and lower case (session ids, remember
// tokens).
// Lower-case hex (a compiled view's file name, a commit) is kept. Neither PHP's server nor
// Laravel writes a request's body or its cookies to these files; the rules above are for
// what an exception's message could still carry (an SQL statement's values, for one). The
// browser runs use the made-up sample household only.

'use strict';

const fs = require('node:fs');
const path = require('node:path');

const EXCERPTS = 5;
const LINES_ONLY = 50;
const LOG_LINES = 60;
const LOG_CHARS = 8000;
const SERVER_LINES = 12;

/** A name whose value is a secret: anything with one of these words in it (csrf_token, laravel_session, XSRF-TOKEN, ...). */
const SECRET_NAME = '[A-Za-z0-9_-]*(?:session|token|password|passphrase|secret|signature|remember|app_key|api_key)[A-Za-z0-9_-]*';
const VALUE = '("[^"\\n]*"|\'[^\'\\n]*\'|[^\\s"\'&;,)\\]}]+)';

/** The same text with the values listed at the top of this file replaced by [redacted]. */
function redact(text) {
  return String(text)
    .replace(/^(\s*(?:set-cookie|cookie|authorization)\s*:\s*).*$/gim, '$1[redacted]')
    // name=value (a query or a cookie) and 'name' => value (a PHP array)
    .replace(new RegExp(`(["']?\\b${SECRET_NAME}["']?\\s*(?:=>|=)\\s*)${VALUE}`, 'gi'), '$1[redacted]')
    // "name": value (JSON)
    .replace(new RegExp(`("${SECRET_NAME}"\\s*:\\s*)${VALUE}`, 'gi'), '$1[redacted]')
    .replace(/\$(?:2[aby]|argon2id|argon2i)\$[^\s"',)\]]+/g, '[redacted hash]')
    .replace(/eyJpdiI6[A-Za-z0-9+/=%_-]+/g, '[redacted encrypted value]')
    .replace(/base64:[A-Za-z0-9+/]{40,}={0,2}/g, 'base64:[redacted]')
    .replace(/\b(?=[A-Za-z0-9]*[A-Z])(?=[A-Za-z0-9]*[a-z])[A-Za-z0-9]{40,}\b/g, '[redacted token]');
}

/** A text cut to at most n lines and LOG_CHARS characters, saying so when it was cut. */
function bounded(text, n, fromEnd = false) {
  let lines = text.replace(/\s+$/, '').split(/\r?\n/);
  let cut = lines.length > n;
  if (cut) lines = fromEnd ? lines.slice(-n) : lines.slice(0, n);
  let out = lines.join('\n');
  if (out.length > LOG_CHARS) {
    // Whole lines only: the last (or first) lines that fit.
    out = fromEnd ? out.slice(out.indexOf('\n', out.length - LOG_CHARS) + 1) : out.slice(0, out.lastIndexOf('\n', LOG_CHARS));
    cut = true;
  }
  const note = `[${fromEnd ? 'earlier' : 'later'} lines left out here; the whole file is in the logs folder]`;
  return cut ? (fromEnd ? `${note}\n${out}` : `${out}\n${note}`) : out;
}

const indent = (text) => text.split('\n').map((l) => `    ${l}`).join('\n');
/** A line of the server's output that says nothing about an error: a connection, or a file served with 2xx or 3xx. */
const noise = (line) => /\s(Accepted|Closing)\s*$/.test(line) || /\s\[[23]\d\d\]: /.test(line) || /^\s*$/.test(line);

class ServerLogs {
  /**
   * @param {{folder: string, run?: string, print?: (line: string) => void, annotate?: boolean}} options
   *   folder: where collect() copies the files; run: the run's name in each event ("sample",
   *   "part 2 of 4"); print: where the excerpts go (console.log by default); annotate: also
   *   mark each server error as an error annotation of the GitHub Actions run (by default
   *   when it runs there).
   */
  constructor({ folder, run = '', print = (line) => console.log(line), annotate = process.env.GITHUB_ACTIONS === 'true' }) {
    this.folder = path.resolve(folder);
    this.run = run;
    this.print = print;
    this.annotate = annotate;
    this.events = [];
    this.app = null;
    this.read = new Map();
    this.expected = () => false;
  }

  /** The install to watch (what app.cjs's start() returned, or the install of an error it threw). */
  use(app) {
    this.app = app;
    for (const s of app.servers) {
      if (s.watched) continue;
      s.watched = true;
      s.child.once('exit', (code, signal) => {
        if (s.stopping) return;
        this.note({ kind: 'server-exit', port: s.port, server: app.servers.indexOf(s), code, signal });
      });
    }
    return this;
  }

  /** A status the run means to see (the 503 of maintenance mode) is not an event. */
  expect(fn) { this.expected = fn; }

  /** Watch one Playwright page: every response of 500 or more, whatever loaded it. */
  attach(page, w) {
    page.on('response', (response) => {
      const status = response.status();
      if (status < 500 || this.expected(status, response)) return;
      const url = new URL(response.url());
      this.note({
        kind: 'response', method: response.request().method(), url: url.pathname + url.search, port: Number(url.port),
        status, worker: w.index, state: w.state || null, resource: response.request().resourceType(),
      });
    });
  }

  logsDir() { return this.app ? path.join(this.app.data, 'storage', 'logs') : null; }

  logFiles() {
    const dir = this.logsDir();
    if (!dir || !fs.existsSync(dir)) return [];
    const out = [];
    const walk = (d) => {
      for (const e of fs.readdirSync(d, { withFileTypes: true })) {
        const full = path.join(d, e.name);
        if (e.isDirectory()) walk(full); else if (e.isFile()) out.push(full);
      }
    };
    walk(dir);
    return out.sort();
  }

  /** What the app's log files gained since the last excerpt. */
  newInAppLog() {
    const parts = [];
    for (const file of this.logFiles()) {
      const size = fs.statSync(file).size;
      const from = this.read.get(file) || 0;
      if (size <= from) continue;
      const fd = fs.openSync(file, 'r');
      const buffer = Buffer.alloc(size - from);
      fs.readSync(fd, buffer, 0, buffer.length, from);
      fs.closeSync(fd);
      this.read.set(file, size);
      parts.push(`${path.relative(this.logsDir(), file)}:\n${buffer.toString('utf8')}`);
    }
    return parts.join('\n');
  }

  serverTail(port) {
    const s = this.app && this.app.servers.find((x) => x.port === port);
    if (!s || !s.logFile || !fs.existsSync(s.logFile)) return null;
    const lines = fs.readFileSync(s.logFile, 'utf8').split(/\r?\n/).filter((l) => !noise(l));
    return lines.slice(-SERVER_LINES).join('\n');
  }

  describe(e) {
    const where = [
      e.worker !== undefined ? `worker ${e.worker}` : null,
      e.port ? `port ${e.port}` : null,
      this.run || null,
      e.state ? `page state "${e.state}"` : null,
    ].filter(Boolean).join('; ');
    if (e.kind === 'response') return `HTTP ${e.status} ${e.method} ${redact(e.url)} (${e.resource}; ${where}) at ${e.time}`;
    if (e.kind === 'server-exit') return `the PHP server for port ${e.port} stopped by itself (exit code ${e.code}${e.signal ? `, signal ${e.signal}` : ''}; ${where}) at ${e.time}`;
    return `${e.kind}${e.detail ? `: ${redact(e.detail)}` : ''} (${where || 'the whole run'}) at ${e.time}`;
  }

  /** Server errors: a response of 500 or more, or a server that stopped by itself. */
  serverErrors() { return this.events.filter((e) => e.kind === 'response' || e.kind === 'server-exit'); }

  note(event) {
    const e = { time: new Date().toISOString(), run: this.run || null, ...event };
    this.events.push(e);
    if (e.kind !== 'response' && e.kind !== 'server-exit') {
      this.print(`Browser test: ${this.describe(e)}`);
      return e;
    }
    const n = this.serverErrors().length;
    if (n > EXCERPTS + LINES_ONLY) return e;
    const line = `Server error ${n}: ${this.describe(e)}`;
    // On GitHub Actions the line is also an error annotation on the run's summary page.
    // (A workflow command: % and line breaks in the message are escaped.)
    if (this.annotate) this.print(`::error title=Browser test server error::${line.replace(/%/g, '%25').replace(/\r/g, '%0D').replace(/\n/g, '%0A')}`);
    else this.print(line);
    if (n <= EXCERPTS) this.excerpt(e.port);
    else if (n === EXCERPTS + LINES_ONLY) this.print(`  (later server errors are counted, not printed; all of them are in what-happened.txt in ${this.folder})`);
    return e;
  }

  /** The bounded excerpt: the app log's new lines, and the end of that server's output. */
  excerpt(port) {
    const added = this.newInAppLog();
    this.print(added
      ? `  The app's log (storage/logs) gained, since the last excerpt:\n${indent(bounded(redact(added), LOG_LINES))}`
      : '  The app\'s log (storage/logs) gained nothing since the last excerpt (an error PHP itself reports is in the server\'s output).');
    const tail = port ? this.serverTail(port) : null;
    if (tail !== null) this.print(`  The last lines of the PHP server's output for port ${port}:\n${indent(bounded(redact(tail), SERVER_LINES, true))}`);
  }

  /**
   * Copies the install's logs (redacted) into the logs folder, with what-happened.txt and
   * events.json, and prints where they are. Synchronous, so it can run in a signal handler
   * before the data folder is removed. Returns the folder, or null when there is no install.
   */
  collect(reason) {
    if (!this.app || !fs.existsSync(this.app.data)) return null;
    if (reason) this.note({ kind: reason.kind, detail: reason.detail });
    fs.mkdirSync(this.folder, { recursive: true });
    const files = [];
    for (const [i, s] of this.app.servers.entries()) {
      if (!s.logFile || !fs.existsSync(s.logFile)) continue;
      const name = `server-${i}.log`;
      const text = redact(fs.readFileSync(s.logFile, 'utf8'));
      fs.writeFileSync(path.join(this.folder, name), text);
      files.push(`${name}: the PHP server's output for port ${s.port} (worker ${i}), ${text.split('\n').length - 1} lines`);
    }
    const logs = this.logFiles();
    for (const file of logs) {
      const name = path.relative(this.logsDir(), file).split(path.sep).join('-');
      const text = redact(fs.readFileSync(file, 'utf8'));
      fs.writeFileSync(path.join(this.folder, name), text);
      files.push(`${name}: the app's log (storage/logs), ${text.split('\n').length - 1} lines`);
    }
    const copied = files.length;
    if (logs.length === 0) files.push('(storage/logs is empty: the app logged nothing at warning level or above)');
    const lines = [
      'Anvil Keep browser test: the server logs of one run',
      `Run: ${this.run || 'the whole run'}. Collected at ${new Date().toISOString()}.`,
      `Install: ${this.app.data} (a throwaway data folder, removed after this copy).`,
      '',
      `Events (${this.events.length}):`,
      ...this.events.map((e) => `  ${this.describe(e)}`),
      '',
      'Files:',
      ...files.map((f) => `  ${f}`),
      '',
      'Redacted in every file here: the Cookie, Set-Cookie and Authorization headers; the value of anything',
      'whose name holds session, token, password, passphrase, secret, signature, remember, app_key or api_key;',
      'password hashes; encrypted values (eyJpdiI6...); base64: keys; and mixed-case runs of 40 or more',
      'letters and digits (session ids, tokens). See tests/browser/server-logs.cjs.',
    ];
    fs.writeFileSync(path.join(this.folder, 'what-happened.txt'), lines.join('\n') + '\n');
    fs.writeFileSync(path.join(this.folder, 'events.json'), JSON.stringify(this.events.map((e) => ({ ...e, url: e.url ? redact(e.url) : undefined, detail: e.detail ? redact(e.detail) : undefined })), null, 2) + '\n');
    // A failed run with no server error yet: show what the app's log holds, if anything.
    if (this.serverErrors().length === 0) this.excerpt(null);
    this.print(`Server logs (${this.events.length} event(s), ${copied} log file(s), what-happened.txt and events.json) copied to ${this.folder}`);
    return this.folder;
  }
}

module.exports = { ServerLogs, redact };
