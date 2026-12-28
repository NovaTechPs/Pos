<?php

use Symfony\Component\Process\Process;

test('bundled PHP caches compiled code while detecting updated application files', function (): void {
    $root = dirname(__DIR__, 2).'/storage/app/desktop-build/stage/php';
    $storage = sys_get_temp_dir().'/wasla-opcache-'.bin2hex(random_bytes(6));
    mkdir($storage.'/framework/cache/php', 0777, true);
    $process = new Process([$root.'/php.exe', '-c', $root.'/php.ini', '-r',
        'echo json_encode(opcache_get_configuration()["directives"]);'], dirname($root).'/backend', ['APP_STORAGE_PATH' => $storage]);
    $process->mustRun();
    $settings = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($settings['opcache.enable'])->toBeTrue()
        ->and($settings['opcache.enable_cli'])->toBeTrue()
        ->and($settings['opcache.validate_timestamps'])->toBeTrue()
        ->and($settings['opcache.revalidate_freq'])->toBe(0)
        ->and($settings['opcache.max_accelerated_files'])->toBeGreaterThanOrEqual(20000);
    expect($settings['opcache.file_cache'])->toBe($storage.'/framework/cache/php')
        ->and($settings['opcache.file_cache_fallback'])->toBeTrue();
})->skip(PHP_OS_FAMILY !== 'Windows' || ! is_file(dirname(__DIR__, 2).'/storage/app/desktop-build/stage/php/php.exe'));

test('desktop runtime preserves local data and isolates production configuration', function (): void {
    $runtime = dirname(__DIR__, 2).'/resources/desktop/runtime.cjs';
    $script = <<<'JAVASCRIPT'
    const assert = require('node:assert/strict');
    const fs = require('node:fs/promises');
    const os = require('node:os');
    const path = require('node:path');
    const { initializeData, buildEnvironment, reservePort, isLocalNavigation } = require(process.argv[1]);
    (async () => {
        const root = await fs.mkdtemp(path.join(os.tmpdir(), 'waslapos-runtime-'));
        const first = await initializeData(root);
        assert.match(first.key, /^base64:/);
        await fs.writeFile(first.database, 'existing invoices');
        const second = await initializeData(root);
        assert.equal(first.key, second.key);
        assert.equal(await fs.readFile(second.database, 'utf8'), 'existing invoices');
        const env = buildEnvironment({ SystemRoot: 'C:/Windows', Path: 'safe', APP_KEY: 'production-secret',
            DB_CONNECTION: 'mysql', DB_DATABASE: 'live', DB_PASSWORD: 'secret', DB_URL: 'mysql://production',
            BRANCH_SYNC_TOKEN: 'production-token', SESSION_DOMAIN: '.waslapos.app' }, root, 'backend', 9000, first.key);
        assert.equal(env.DB_CONNECTION, 'sqlite');
        assert.equal(env.DB_DATABASE, first.database);
        assert.equal(env.APP_KEY, first.key);
        assert.equal(env.APP_URL, 'http://127.0.0.1:9000');
        assert.equal(env.BRANCH_SYNC_MODE, 'edge');
        assert.equal(env.BRANCH_SYNC_SERVER_URL, 'https://waslapos.app');
        assert.equal(env.DB_PASSWORD, undefined);
        assert.equal(env.DB_URL, undefined);
        assert.equal(env.BRANCH_SYNC_TOKEN, undefined);
        assert.equal(env.APP_DEBUG, 'false');
        assert.equal(env.SESSION_DOMAIN, 'null');
        assert.ok(isLocalNavigation('http://127.0.0.1:9000/dashboard/pos', env.APP_URL));
        assert.ok(!isLocalNavigation('https://waslapos.app', env.APP_URL));
        assert.ok(!isLocalNavigation('http://127.0.0.1:9001', env.APP_URL));
        assert.ok(!isLocalNavigation('javascript:alert(1)', env.APP_URL));
        assert.ok((await reservePort()) > 0);
        assert.ok(path.resolve(root).startsWith(path.resolve(os.tmpdir()) + path.sep));
        await fs.rm(root, { recursive: true, force: true });
        console.log('DESKTOP_RUNTIME_OK');
    })().catch(error => { console.error(error); process.exitCode = 1; });
    JAVASCRIPT;
    $process = new Process(['node', '-e', $script, $runtime]);
    $process->run();

    expect($process->getErrorOutput())->toBe('');
    expect($process->isSuccessful())->toBeTrue();
    expect($process->getOutput())->toContain('DESKTOP_RUNTIME_OK');
});

test('desktop synchronization coalesces requests and never overlaps upload and catalog download', function (): void {
    $script = <<<'JS'
    const assert = require('node:assert/strict');
    const { createSyncRunner } = require(process.argv[1]);
    (async () => {
        let release; let uploads = 0, downloads = 0, active = 0, peak = 0;
        const run = createSyncRunner(async () => { active++; peak = Math.max(peak, active); uploads++; if (uploads === 1) await new Promise(resolve => release = resolve); active--; },
            async () => { active++; peak = Math.max(peak, active); downloads++; active--; }, error => { throw error; });
        const first = run();
        const second = run(true);
        assert.equal(first, second);
        run(true);
        release();
        await first;
        assert.equal(peak, 1);
        assert.equal(downloads, 1);
        await run(true);
        assert.equal(downloads, 2);
        console.log('DESKTOP_SYNC_SERIAL_OK');
    })().catch(error => { console.error(error); process.exitCode = 1; });
    JS;
    $process = new Process(['node', '-e', $script, dirname(__DIR__, 2).'/resources/desktop/runtime.cjs']);
    $process->mustRun();
    expect($process->getOutput())->toContain('DESKTOP_SYNC_SERIAL_OK');
});

test('desktop checks migrations once per release and retries failed or reset databases', function (): void {
    $script = <<<'JS'
    const assert = require('node:assert/strict');
    const fs = require('node:fs/promises'), path = require('node:path'), os = require('node:os');
    const { initializeData, ensureMigrations } = require(process.argv[1]);
    (async () => {
        const root = await fs.mkdtemp(path.join(os.tmpdir(), 'wasla-migration-'));
        try {
            const { database } = await initializeData(root);
            let runs = 0;
            const migrate = async () => { runs++; await fs.writeFile(database, 'test database'); };
            assert.equal(await ensureMigrations(root, database, '1', migrate), true);
            assert.equal(await ensureMigrations(root, database, '1', migrate), false);
            assert.equal(runs, 1);
            await assert.rejects(ensureMigrations(root, database, '2', async () => { throw Error('failed'); }));
            assert.equal(await ensureMigrations(root, database, '2', migrate), true);
            assert.equal(runs, 2);
            await fs.writeFile(database, '');
            assert.equal(await ensureMigrations(root, database, '2', migrate), true);
            await fs.writeFile(path.join(root, 'migration-state.json'), '{broken');
            assert.equal(await ensureMigrations(root, database, '2', migrate), true);
            const replacement = path.join(root, 'replacement.sqlite');
            await fs.writeFile(replacement, 'replacement database');
            await fs.unlink(database);
            await fs.rename(replacement, database);
            assert.equal(await ensureMigrations(root, database, '2', migrate), true);
            assert.equal(runs, 5);
            console.log('DESKTOP_MIGRATIONS_OK');
        } finally { await fs.rm(root, { recursive: true, force: true }); }
    })().catch(error => { console.error(error); process.exitCode = 1; });
    JS;
    $process = new Process(['node', '-e', $script, dirname(__DIR__, 2).'/resources/desktop/runtime.cjs']);
    $process->mustRun();
    expect($process->getOutput())->toContain('DESKTOP_MIGRATIONS_OK');
});

test('the desktop app keeps one local backup per day and never loses a good one to a failed copy', function (): void {
    $script = <<<'JAVASCRIPT'
    const assert = require('node:assert/strict');
    const fs = require('node:fs/promises');
    const os = require('node:os');
    const path = require('node:path');
    const { backupToday } = require(process.argv[1]);
    (async () => {
        const root = await fs.mkdtemp(path.join(os.tmpdir(), 'waslapos-backup-'));
        const folder = path.join(root, 'backups');
        await fs.mkdir(folder);
        await fs.writeFile(path.join(folder, 'before-0.1.13.sqlite'), 'upgrade');
        for (let day = 1; day <= 16; day++) {
            await backupToday(root, target => fs.writeFile(target, 'day ' + day), new Date(2026, 11, day));
        }
        const names = (await fs.readdir(folder)).sort();
        assert.equal(names.length, 15);
        assert.ok(names.includes('before-0.1.13.sqlite'));
        assert.ok(!names.includes('daily-2026-12-02.sqlite'));
        assert.ok(names.includes('daily-2026-12-03.sqlite'));
        const today = new Date(2026, 11, 16);
        await backupToday(root, target => fs.writeFile(target, 'later'), today);
        await assert.rejects(backupToday(root, async target => { await fs.writeFile(target, 'half'); throw new Error('disk'); }, today));
        assert.equal(await fs.readFile(path.join(folder, 'daily-2026-12-16.sqlite'), 'utf8'), 'later');
        await fs.rm(root, { recursive: true, force: true });
        console.log('DAILY_BACKUP_OK');
    })().catch(error => { console.error(error); process.exitCode = 1; });
    JAVASCRIPT;
    $process = new Process(['node', '-e', $script, dirname(__DIR__, 2).'/resources/desktop/runtime.cjs']);
    $process->mustRun();
    expect($process->getOutput())->toContain('DAILY_BACKUP_OK');
});

test('desktop asks how a new installation works once and keeps linked installations linked', function (): void {
    $script = <<<'JS'
    const assert = require('node:assert/strict');
    const fs = require('node:fs/promises'), path = require('node:path'), os = require('node:os');
    const { initializeData, chooseMode, machineFingerprint, buildEnvironment } = require(process.argv[1]);
    (async () => {
        const fresh = await fs.mkdtemp(path.join(os.tmpdir(), 'wasla-mode-'));
        const linked = await fs.mkdtemp(path.join(os.tmpdir(), 'wasla-mode-'));
        try {
            let asked = 0;
            const { database } = await initializeData(fresh);
            assert.equal(await chooseMode(fresh, database, async () => { asked++; return 'standalone'; }), 'standalone');
            assert.equal(await chooseMode(fresh, database, async () => { asked++; return 'edge'; }), 'standalone');
            assert.equal(asked, 1);
            const existing = await initializeData(linked);
            await fs.writeFile(existing.database, 'invoices from before');
            assert.equal(await chooseMode(linked, existing.database, async () => { asked++; return 'standalone'; }), 'edge');
            assert.equal(asked, 1);

            const output = '\r\nHKEY_LOCAL_MACHINE\\SOFTWARE\\Microsoft\\Cryptography\r\n    MachineGuid    REG_SZ    1B2C-ABC\r\n';
            const first = await machineFingerprint(callback => callback(null, output));
            assert.match(first, /^[0-9a-f]{64}$/);
            assert.equal(await machineFingerprint(callback => callback(null, output.replace('1B2C-ABC', '1b2c-abc'))), first);
            assert.equal(await machineFingerprint(callback => callback(new Error('denied'))), '');

            const standalone = buildEnvironment({}, fresh, 'backend', 9000, 'key', 'standalone', first);
            assert.equal(standalone.BRANCH_SYNC_MODE, 'standalone');
            assert.equal(standalone.DESKTOP_MACHINE_ID, first);
            assert.equal(buildEnvironment({}, fresh, 'backend', 9000, 'key', 'anything').BRANCH_SYNC_MODE, 'edge');
            console.log('DESKTOP_MODE_OK');
        } finally {
            await fs.rm(fresh, { recursive: true, force: true });
            await fs.rm(linked, { recursive: true, force: true });
        }
    })().catch(error => { console.error(error); process.exitCode = 1; });
    JS;
    $process = new Process(['node', '-e', $script, dirname(__DIR__, 2).'/resources/desktop/runtime.cjs']);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->getOutput())->toContain('DESKTOP_MODE_OK');
});

test('restoring a backup keeps the current data aside and refuses a file that is not a store backup', function (): void {
    $script = <<<'JAVASCRIPT'
    const assert = require('node:assert/strict');
    const fs = require('node:fs/promises');
    const os = require('node:os');
    const path = require('node:path');
    const { restoreBackup } = require(process.argv[1]);
    (async () => {
        const root = await fs.mkdtemp(path.join(os.tmpdir(), 'waslapos-restore-'));
        await fs.mkdir(path.join(root, 'backups'));
        const database = path.join(root, 'database.sqlite');
        await fs.writeFile(database, 'today');
        await fs.writeFile(database + '-wal', 'today journal');
        await fs.writeFile(path.join(root, 'migration-state.json'), '{}');
        const usb = path.join(root, 'usb.sqlite');
        await fs.writeFile(usb, 'last week');
        const copy = (source, destination) => fs.copyFile(source, destination);

        await assert.rejects(restoreBackup(root, database, usb, async () => { throw new Error('not a backup'); }, copy));
        assert.equal(await fs.readFile(database, 'utf8'), 'today');

        const safety = await restoreBackup(root, database, usb, async () => {}, copy, new Date(Date.UTC(2026, 11, 21, 18, 30, 5)));
        assert.equal(path.basename(safety), 'before-restore-2026-12-21-18-30-05.sqlite');
        assert.equal(await fs.readFile(safety, 'utf8'), 'today');
        assert.equal(await fs.readFile(database, 'utf8'), 'last week');
        await assert.rejects(fs.access(database + '-wal'));
        await assert.rejects(fs.access(path.join(root, 'migration-state.json')));
        await fs.rm(root, { recursive: true, force: true });
        console.log('RESTORE_OK');
    })().catch(error => { console.error(error); process.exitCode = 1; });
    JAVASCRIPT;
    $process = new Process(['node', '-e', $script, dirname(__DIR__, 2).'/resources/desktop/runtime.cjs']);
    $process->mustRun();
    expect($process->getOutput())->toContain('RESTORE_OK');
});

test('only a sound store database passes the restore check', function (): void {
    $folder = sys_get_temp_dir().'/wasla-verify-'.bin2hex(random_bytes(4));
    mkdir($folder);
    $store = new PDO('sqlite:'.$folder.'/store.sqlite');
    foreach (['migrations', 'tenants', 'users', 'products', 'orders'] as $table) {
        $store->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY)");
    }
    $store->exec('INSERT INTO tenants (id) VALUES (1)');
    $store = null;
    file_put_contents($folder.'/photo.sqlite', 'not a database at all');
    $verify = fn (string $file): Process => tap(new Process([PHP_BINARY, dirname(__DIR__, 2).'/resources/desktop/verify-backup.php', $folder.'/'.$file]))->run();

    expect($verify('store.sqlite')->isSuccessful())->toBeTrue()
        ->and($verify('photo.sqlite')->isSuccessful())->toBeFalse()
        ->and($verify('photo.sqlite')->getErrorOutput())->toContain('ليس نسخة احتياطية صالحة');
    array_map('unlink', glob($folder.'/*'));
    rmdir($folder);
});

test('another device of a standalone store remembers the main device address it reaches over the network', function (): void {
    $script = <<<'JS'
    const assert = require('node:assert/strict');
    const fs = require('node:fs/promises'), path = require('node:path'), os = require('node:os');
    const { initializeData, chooseMode, stationAddress, lanAddresses, readStation, saveStation, reservePort, STATION_PORT } = require(process.argv[1]);
    (async () => {
        const root = await fs.mkdtemp(path.join(os.tmpdir(), 'wasla-station-'));
        try {
            const { database } = await initializeData(root);
            assert.equal(await chooseMode(root, database, async () => 'station'), 'station');
            assert.equal(await readStation(root), null);
            await saveStation(root, 'http://192.168.1.5:8765');
            assert.equal(await chooseMode(root, database, async () => 'edge'), 'station');
            assert.equal(await readStation(root), 'http://192.168.1.5:8765');

            assert.equal(STATION_PORT, 8765);
            assert.equal(stationAddress(' 192.168.1.5 '), 'http://192.168.1.5:8765');
            assert.equal(stationAddress('192.168.1.5:9000'), 'http://192.168.1.5:9000');
            assert.equal(stationAddress('http://pos-main:8765/dashboard'), 'http://pos-main:8765');
            for (const wrong of ['', 'ftp://192.168.1.5', 'https://user:secret@192.168.1.5', 'http://']) assert.equal(stationAddress(wrong), null, wrong);

            assert.deepEqual(lanAddresses({
                loopback: [{ address: '127.0.0.1', family: 'IPv4', internal: true }],
                wifi: [{ address: 'fe80::1', family: 'IPv6', internal: false }, { address: '192.168.1.5', family: 'IPv4', internal: false }],
                cable: [{ address: '10.0.0.7', family: 4, internal: false }],
            }), ['http://192.168.1.5:8765', 'http://10.0.0.7:8765']);

            const taken = await reservePort();
            const holder = require('node:net').createServer().listen(taken, '127.0.0.1');
            await new Promise(resolve => holder.once('listening', resolve));
            await assert.rejects(reservePort(taken, '127.0.0.1'));
            holder.close();
            console.log('STATION_OK');
        } finally {
            await fs.rm(root, { recursive: true, force: true });
        }
    })().catch(error => { console.error(error); process.exitCode = 1; });
    JS;
    $process = new Process(['node', '-e', $script, dirname(__DIR__, 2).'/resources/desktop/runtime.cjs']);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->getOutput())->toContain('STATION_OK');
});

test('a PHP command that crashes while closing runs again, and a real failure is reported at once with all its output', function (): void {
    $script = <<<'JAVASCRIPT'
    const assert = require('node:assert/strict');
    const fs = require('node:fs');
    const os = require('node:os');
    const path = require('node:path');
    const childProcess = require('node:child_process');
    const spawn = childProcess.spawn;
    // Stands in for PHP: "-c <ini> <program>" runs the program with Node.
    childProcess.spawn = (command, args, options) => spawn(command, ['-e', args[2], args[1]], options);
    const { runPhp } = require(process.argv[1]);
    (async () => {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'waslapos-php-'));
        const run = async (name, program) => {
            const counter = path.join(root, name);
            const result = await runPhp(process.execPath, counter, [`const fs = require('fs'); fs.appendFileSync(process.argv[1], 'x');
                const runs = fs.readFileSync(process.argv[1], 'utf8').length; ${program}`], {}).then(output => ({ output }), error => ({ error: error.message }));
            return { ...result, runs: fs.readFileSync(counter, 'utf8').length };
        };
        const crash = process.platform === 'win32' ? 0xC0000374 : null;
        if (crash) {
            assert.deepEqual(await run('recovers', `console.log('run ' + runs); process.exitCode = runs < 3 ? ${crash} : 0;`), { output: 'run 3\n', runs: 3 });
            const always = await run('always', `process.exitCode = ${crash};`);
            assert.equal(always.runs, 4);
            assert.match(always.error, /PHP exited with 3221226356/);
        }
        const failed = await run('fails', `console.log('x'.repeat(200000) + 'the reason'); process.exitCode = 1;`);
        assert.equal(failed.runs, 1);
        assert.match(failed.error, /^PHP exited with 1: x+the reason\n$/);
        fs.rmSync(root, { recursive: true, force: true });
        console.log('PHP_RETRY_OK');
    })().catch(error => { console.error(error); process.exitCode = 1; });
    JAVASCRIPT;
    $process = new Process(['node', '-e', $script, dirname(__DIR__, 2).'/resources/desktop/runtime.cjs']);
    $process->mustRun();
    expect($process->getOutput())->toContain('PHP_RETRY_OK');
});
