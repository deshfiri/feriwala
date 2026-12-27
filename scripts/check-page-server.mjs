#!/usr/bin/env node
/**
 * Starts the page server once, the way the live site does, and stops it again:
 *
 *   npm run check:ssr
 *
 * Everything at the top of app.tsx, and of whatever it imports, runs there too,
 * where there is no window. One line that forgot this kept the live page server
 * from starting from 2026-12-26 on. No page failed, each was drawn by the
 * browser alone, so no test and no log said a word: a slow phone only waited
 * three times as long for its first page.
 */
import { spawn } from 'node:child_process';

const HEALTH = 'http://127.0.0.1:13714/health';
const PATIENCE_MS = 30_000;

const answers = () =>
    fetch(HEALTH).then(
        (response) => response.ok,
        () => false,
    );

if (await answers()) {
    console.error(
        'Another page server is running on port 13714: stop it first.',
    );
    process.exit(1);
}

const server = spawn(process.execPath, ['bootstrap/ssr/app.js'], {
    stdio: ['ignore', 'pipe', 'pipe'],
});
let said = '';
let ended = false;

server.stdout.on('data', (text) => (said += text));
server.stderr.on('data', (text) => (said += text));
server.on('exit', () => (ended = true));

const until = Date.now() + PATIENCE_MS;
let up = false;

while (!up && !ended && Date.now() < until) {
    await new Promise((resolve) => setTimeout(resolve, 200));
    up = await answers();
}

server.kill();

if (!up) {
    console.error(`The page server did not start.\n\n${said.trim()}`);
    process.exit(1);
}

console.log('The page server starts.');
