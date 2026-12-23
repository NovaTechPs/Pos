const fs = require('node:fs/promises');
const path = require('node:path');
const crypto = require('node:crypto');
const net = require('node:net');
const { spawn } = require('node:child_process');

async function initializeData(dataRoot) {
    for (const directory of ['logs', 'backups', 'storage/app/private', 'storage/app/public',
        'storage/framework/cache/data', 'storage/framework/cache/php', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs']) {
        await fs.mkdir(path.join(dataRoot, directory), { recursive: true });
    }
    const keyFile = path.join(dataRoot, 'application-key');
    try {
        await fs.writeFile(keyFile, 'base64:' + crypto.randomBytes(32).toString('base64'), { flag: 'wx', mode: 0o600 });
    } catch (error) {
        if (error.code !== 'EEXIST') throw error;
    }
    const database = path.join(dataRoot, 'database.sqlite');
    try {
        await fs.writeFile(database, '', { flag: 'wx', mode: 0o600 });
    } catch (error) {
        if (error.code !== 'EEXIST') throw error;
    }
    return { key: (await fs.readFile(keyFile, 'utf8')).trim(), database };
}

function buildEnvironment(parent, dataRoot, backendRoot, port, key, mode = 'edge', machineId = '') {
    const environment = {};
    for (const [name, value] of Object.entries(parent)) {
        if (['systemroot', 'windir', 'path', 'pathext', 'temp', 'tmp', 'comspec', 'userprofile',
            'appdata', 'localappdata', 'programdata', 'programfiles', 'programfiles(x86)', 'processor_architecture'].includes(name.toLowerCase())) {
            environment[name] = value;
        }
    }
    return { ...environment, APP_NAME: 'WaslaPOS', APP_ENV: 'production', APP_DEBUG: 'false',
        APP_DESKTOP: 'true', APP_KEY: key, APP_URL: `http://127.0.0.1:${port}`,
        APP_STORAGE_PATH: path.join(dataRoot, 'storage'),
        DB_CONNECTION: 'sqlite', DB_DATABASE: path.join(dataRoot, 'database.sqlite'),
        DB_FOREIGN_KEYS: 'true', DB_BUSY_TIMEOUT: '10000', DB_JOURNAL_MODE: 'WAL', DB_SYNCHRONOUS: 'NORMAL',
        CACHE_STORE: 'file', SESSION_DRIVER: 'file', SESSION_SECURE_COOKIE: 'false', SESSION_DOMAIN: 'null',
        SESSION_LIFETIME: '720', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'log', LOG_CHANNEL: 'single',
        BRANCH_SYNC_MODE: mode === 'standalone' ? 'standalone' : 'edge', BRANCH_SYNC_SERVER_URL: 'https://waslapos.app',
        DESKTOP_MACHINE_ID: machineId,
        BCRYPT_ROUNDS: '12', LARAVEL_STORAGE_PATH: path.join(dataRoot, 'storage'),
        VIEW_COMPILED_PATH: path.join(dataRoot, 'storage/framework/views'),
        APP_CONFIG_CACHE: path.join(dataRoot, 'unused-config-cache.php'),
        APP_ROUTES_CACHE: path.join(dataRoot, 'unused-routes-cache.php'),
        APP_EVENTS_CACHE: path.join(dataRoot, 'unused-events-cache.php'),
    };
}

/**
 * How this device works, chosen once: 'edge' (linked to an online account; sells offline and uploads later),
 * 'standalone' (the device is the store's only server, without internet) or 'station' (another device of a
 * standalone store, working on its main device over the shop's network). An installation that already has
 * data was linked online before this choice existed, so it stays 'edge' without asking.
 */
async function chooseMode(dataRoot, database, ask) {
    const file = path.join(dataRoot, 'mode.json');
    try {
        const saved = JSON.parse(await fs.readFile(file, 'utf8')).mode;
        if (['edge', 'standalone', 'station'].includes(saved)) return saved;
    } catch { /* No choice was saved yet. */ }
    const answer = (await fs.stat(database)).size > 0 ? 'edge' : await ask();
    const mode = ['standalone', 'station'].includes(answer) ? answer : 'edge';
    await fs.writeFile(file, JSON.stringify({ mode }), { mode: 0o600 });
    return mode;
}

/** The port a standalone main device listens on for the shop's other devices. */
const STATION_PORT = 8765;

/**
 * The main device's address as typed on another device: «192.168.1.5», «192.168.1.5:8765» or a full
 * http address. Returns its origin, such as http://192.168.1.5:8765, or null when it is not an address.
 */
function stationAddress(typed) {
    let text = String(typed || '').trim();
    if (text === '') return null;
    if (/^[a-z][a-z0-9+.-]*:\/\//i.test(text) && !/^https?:\/\//i.test(text)) return null;
    if (!/^https?:\/\//i.test(text)) text = 'http://' + text;
    try {
        const url = new URL(text);
        if (url.protocol !== 'http:' || url.username || url.password || !url.hostname) return null;
        if (!url.port) url.port = String(STATION_PORT);
        return url.origin;
    } catch {
        return null;
    }
}

/** The addresses the shop's other devices can use to reach this one: its IPv4 addresses on the local network. */
function lanAddresses(interfaces, port = STATION_PORT) {
    return Object.values(interfaces).flat()
        .filter(entry => entry && (entry.family === 'IPv4' || entry.family === 4) && !entry.internal)
        .map(entry => `http://${entry.address}:${port}`);
}

async function readStation(dataRoot) {
    try {
        return stationAddress(JSON.parse(await fs.readFile(path.join(dataRoot, 'mode.json'), 'utf8')).server);
    } catch {
        return null;
    }
}

async function saveStation(dataRoot, server) {
    await fs.writeFile(path.join(dataRoot, 'mode.json'), JSON.stringify({ mode: 'station', server }), { mode: 0o600 });
}

/** The Windows installation's own identifier, hashed, so a standalone activation code works on this computer only. */
function machineFingerprint(readRegistry) {
    return new Promise(resolve => {
        readRegistry((error, output) => {
            const guid = !error && /MachineGuid\s+REG_SZ\s+(\S+)/i.exec(String(output))?.[1];
            resolve(guid ? crypto.createHash('sha256').update('wasla-machine|' + guid.toLowerCase()).digest('hex') : '');
        });
    });
}

/** A free port on this computer: any, or the one asked for (rejected when another program holds it). */
function reservePort(port = 0, host = '127.0.0.1') {
    return new Promise((resolve, reject) => {
        const server = net.createServer();
        server.on('error', reject);
        server.listen(port, host, () => {
            const port = server.address().port;
            server.close(() => resolve(port));
        });
    });
}

// Windows' codes for a program stopped by damaged memory or an invalid memory access.
const PHP_CRASHES = [0xC0000374, 0xC0000005];

/**
 * Runs one PHP command and returns all it printed. The bundled PHP sometimes crashes while closing, after its
 * work is done, so a crashed command runs again: every command given here is safe to repeat. Windows protects a
 * program that crashed three times, so the fourth attempt normally passes.
 */
async function runPhp(php, ini, args, options, attempts = 4) {
    const { onSpawn, ...spawnOptions } = options;
    for (let attempt = 1; ; attempt++) {
        const { code, output } = await new Promise((resolve, reject) => {
            const child = spawn(php, ['-c', ini, ...args], { ...spawnOptions, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
            onSpawn?.(child);
            let output = '';
            child.stdout.on('data', chunk => { output += chunk.toString(); });
            child.stderr.on('data', chunk => { output += chunk.toString(); });
            child.on('error', reject);
            // 'close' comes after the last output was read; 'exit' may come before it.
            child.on('close', code => resolve({ code, output }));
        });
        if (code === 0) return output;
        if (!PHP_CRASHES.includes(code) || attempt >= attempts) throw new Error(`PHP exited with ${code}: ${output.slice(-5000)}`);
    }
}

function isLocalNavigation(target, origin) {
    try { return new URL(target).origin === origin; } catch { return false; }
}

function createSyncRunner(push, pull, onError) {
    let active;
    let catalogRequested = false;
    return (includeCatalog = false) => {
        catalogRequested ||= includeCatalog;
        if (active) return active;
        active = (async () => {
            do {
                const download = catalogRequested;
                catalogRequested = false;
                try { await push(); } catch (error) { onError(error); }
                if (download) {
                    try { await pull(); } catch (error) { onError(error); }
                }
            } while (catalogRequested);
        })().finally(() => { active = null; });
        return active;
    };
}

async function ensureMigrations(dataRoot, database, version, migrate) {
    const marker = path.join(dataRoot, 'migration-state.json');
    const before = await fs.stat(database);
    try {
        const previous = JSON.parse(await fs.readFile(marker, 'utf8'));
        if (before.size > 0 && previous.version === version && previous.databaseBirthtimeMs === before.birthtimeMs
            && previous.databaseFileId === before.ino) return false;
    } catch { /* Missing or incomplete markers require a normal migration check. */ }
    await migrate();
    const after = await fs.stat(database);
    await fs.writeFile(marker, JSON.stringify({ version, databaseBirthtimeMs: after.birthtimeMs, databaseFileId: after.ino }), { mode: 0o600 });
    return true;
}

/**
 * Keeps one copy of the local database per day, refreshed through the day, so work that was not uploaded yet
 * survives a damaged database. The copy is written aside first: a failed one never replaces a good one.
 */
async function backupToday(dataRoot, copy, now = new Date(), keepDays = 14) {
    const folder = path.join(dataRoot, 'backups');
    const day = [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-');
    const target = path.join(folder, `daily-${day}.sqlite`);
    const partial = target + '.partial';
    await fs.rm(partial, { force: true });
    await copy(partial);
    await fs.rename(partial, target);
    const daily = (await fs.readdir(folder)).filter(name => /^daily-\d{4}-\d{2}-\d{2}\.sqlite$/.test(name)).sort();
    for (const name of daily.slice(0, -keepDays)) await fs.rm(path.join(folder, name), { force: true });
    return target;
}

/**
 * Puts a chosen backup (from a USB drive or a folder) in place of the device's database, while its local
 * server is stopped. The file is checked first, and the current data is kept in the backups folder, so a
 * wrong choice can be undone. The migration marker is removed so the next start updates an older backup.
 */
async function restoreBackup(dataRoot, database, chosen, verify, copy, now = new Date()) {
    await verify(chosen);
    const stamp = now.toISOString().slice(0, 19).replace(/[:T]/g, '-');
    const safety = path.join(dataRoot, 'backups', `before-restore-${stamp}.sqlite`);
    await copy(database, safety);
    const incoming = database + '.restoring';
    await fs.rm(incoming, { force: true });
    await copy(chosen, incoming);
    for (const suffix of ['-wal', '-shm']) await fs.rm(database + suffix, { force: true });
    await fs.rename(incoming, database);
    await fs.rm(path.join(dataRoot, 'migration-state.json'), { force: true });
    return safety;
}

module.exports = { initializeData, buildEnvironment, chooseMode, machineFingerprint, reservePort, runPhp, isLocalNavigation, createSyncRunner, ensureMigrations, backupToday, restoreBackup,
    STATION_PORT, stationAddress, lanAddresses, readStation, saveStation };
