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
 * How this device works, chosen once: 'edge' (linked to an online account; sells offline and uploads later)
 * or 'standalone' (the device is the store's only server, without internet). An installation that already
 * has data was linked online before this choice existed, so it stays 'edge' without asking.
 */
async function chooseMode(dataRoot, database, ask) {
    const file = path.join(dataRoot, 'mode.json');
    try {
        const saved = JSON.parse(await fs.readFile(file, 'utf8')).mode;
        if (saved === 'edge' || saved === 'standalone') return saved;
    } catch { /* No choice was saved yet. */ }
    const mode = (await fs.stat(database)).size > 0 ? 'edge' : (await ask()) === 'standalone' ? 'standalone' : 'edge';
    await fs.writeFile(file, JSON.stringify({ mode }), { mode: 0o600 });
    return mode;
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

function reservePort() {
    return new Promise((resolve, reject) => {
        const server = net.createServer();
        server.on('error', reject);
        server.listen(0, '127.0.0.1', () => {
            const port = server.address().port;
            server.close(() => resolve(port));
        });
    });
}

function runPhp(php, ini, args, options) {
    return new Promise((resolve, reject) => {
        const { onSpawn, ...spawnOptions } = options;
        const child = spawn(php, ['-c', ini, ...args], { ...spawnOptions, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
        onSpawn?.(child);
        let output = '';
        child.stdout.on('data', chunk => { output += chunk.toString(); });
        child.stderr.on('data', chunk => { output += chunk.toString(); });
        child.on('error', reject);
        child.on('exit', code => code === 0 ? resolve(output) : reject(new Error(`PHP exited with ${code}: ${output.slice(-5000)}`)));
    });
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

module.exports = { initializeData, buildEnvironment, chooseMode, machineFingerprint, reservePort, runPhp, isLocalNavigation, createSyncRunner, ensureMigrations, backupToday, restoreBackup };
