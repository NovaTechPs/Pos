const { app, BrowserWindow, Menu, dialog, ipcMain, net, shell } = require('electron');
const fs = require('node:fs/promises');
const { createWriteStream } = require('node:fs');
const path = require('node:path');
const { spawn, execFile } = require('node:child_process');
const { initializeData, buildEnvironment, chooseMode, machineFingerprint, reservePort, runPhp, isLocalNavigation, createSyncRunner, ensureMigrations, backupToday, restoreBackup } = require('./runtime.cjs');
const { pageKey, printerMenu, printSnapshot, savePdfForPrinting } = require('./printing.cjs');
const { centralUrl, isCentralNavigation, centralReachable, isConnectionFailure } = require('./central.cjs');

const smokeTest = process.argv.includes('--smoke-test');
if (smokeTest && process.env.WASLA_DESKTOP_TEST_DATA) app.setPath('userData', process.env.WASLA_DESKTOP_TEST_DATA);
app.setAppUserModelId('app.waslapos.desktop');
const singleInstance = app.requestSingleInstanceLock();
let window;
let server;
let syncTimer;
let closing = false;
let origin;
let preferences = {};
let synchronizeNow = async () => {};
/** 'edge' (linked online) or 'standalone' (the device is the store's only server); see chooseMode. */
let mode = 'edge';
let php;
let ini;
let phpOptions;
let databasePath;
const children = new Set();
const dataRoot = app.getPath('userData');
let centralServer = 'https://waslapos.app';
let centralWindow;
let centralLastUrl;
let centralRetryTimer;

/**
 * Store pages other than the point of sale open here from the central server, so they always show live data.
 * When the connection drops, the window shows an offline notice, the point of sale (which keeps selling locally)
 * comes to the front, and the page reopens by itself once the server answers again.
 */
function openCentralWindow(url) {
    centralLastUrl = url;
    if (!centralWindow || centralWindow.isDestroyed()) {
        centralWindow = new BrowserWindow({ width: 1440, height: 960, minWidth: 1024, minHeight: 700,
            backgroundColor: '#f3f6fc', title: 'WaslaPOS — النظام المركزي', parent: undefined,
            webPreferences: { preload: path.join(__dirname, 'central-preload.cjs'), nodeIntegration: false,
                contextIsolation: true, sandbox: true } });
        centralWindow.setMenu(null);
        centralWindow.maximize();
        const contents = centralWindow.webContents;
        contents.on('will-navigate', (event, target) => {
            if (!isCentralNavigation(target, centralServer)) {
                event.preventDefault();
                if (target.startsWith('https://')) shell.openExternal(target);
            }
        });
        contents.setWindowOpenHandler(({ url: target }) => {
            if (target === 'about:blank' || isCentralNavigation(target, centralServer)) {
                return { action: 'allow', overrideBrowserWindowOptions: {
                    webPreferences: { nodeIntegration: false, contextIsolation: true, sandbox: true } } };
            }
            if (target.startsWith('https://')) shell.openExternal(target);
            return { action: 'deny' };
        });
        contents.on('did-navigate', (event, target) => {
            if (isCentralNavigation(target, centralServer)) centralLastUrl = target;
        });
        contents.on('did-fail-load', (event, errorCode, description, target, isMainFrame) => {
            if (!isMainFrame || !isConnectionFailure(errorCode) || closing) return;
            if (isCentralNavigation(target, centralServer)) centralLastUrl = target;
            void contents.loadFile(path.join(__dirname, 'central-offline.html'));
            if (window && !window.isDestroyed()) window.focus();
            clearInterval(centralRetryTimer);
            centralRetryTimer = setInterval(async () => {
                if (closing || !centralWindow || centralWindow.isDestroyed()) return clearInterval(centralRetryTimer);
                if (await centralReachable(net.fetch, centralServer)) {
                    clearInterval(centralRetryTimer);
                    void centralWindow.loadURL(centralLastUrl);
                }
            }, 15000);
        });
        centralWindow.on('closed', () => { clearInterval(centralRetryTimer); centralWindow = undefined; });
    }
    clearInterval(centralRetryTimer);
    if (centralWindow.isMinimized()) centralWindow.restore();
    centralWindow.focus();
    // A failed load is handled by did-fail-load; redirects such as the sign-in page are normal.
    return centralWindow.loadURL(url).catch(() => {});
}

function stopChildren() {
    clearInterval(syncTimer);
    for (const child of children) {
        if (!child.killed) child.kill();
    }
}

async function showMenu() {
    const printers = await window.webContents.getPrintersAsync();
    const changePrinter = async (key, printer) => {
        if (key === null) preferences.printer = printer;
        else {
            preferences.pagePrinters ||= {};
            if (printer === undefined) delete preferences.pagePrinters[key];
            else preferences.pagePrinters[key] = printer;
        }
        await savePreferences();
        await showMenu();
    };
    Menu.setApplicationMenu(Menu.buildFromTemplate([
        { label: 'WaslaPOS', submenu: [
            ...(mode === 'standalone' ? [
                { label: 'تفعيل الاشتراك', click: () => { if (!closing) void window.loadURL(origin + '/standalone/license'); } },
            ] : [
                { label: 'ترحيل العمليات', click: () => { if (!closing) void window.loadURL(origin + '/dashboard/device-upload'); } },
                { label: 'تحديث البيانات من السيرفر', click: async () => { await synchronizeNow(); if (!closing) window.webContents.reload(); } },
                { label: 'النظام الكامل (أونلاين)', click: async () => {
                    if (await centralReachable(net.fetch, centralServer)) await openCentralWindow(centralUrl(centralServer, '/dashboard'));
                    else dialog.showMessageBox(window, { type: 'info', message: 'لا يوجد اتصال بالسيرفر الآن. نقطة البيع تعمل دون اتصال.' });
                } },
            ]),
            { label: 'نسخة احتياطية إلى فلاشة أو مجلد…', click: backupToChosenFolder },
            { label: 'استرجاع نسخة احتياطية من فلاشة أو مجلد…', click: restoreFromChosenFile },
            { label: 'مجلد البيانات والنسخ الاحتياطية', click: () => shell.openPath(dataRoot) },
            { type: 'separator' }, { role: 'quit', label: 'خروج' },
        ] },
        { label: 'الطابعة', submenu: [
            { label: 'اختيار طابعة للصفحة المفتوحة…', click: async () => {
                const url = await window.webContents.executeJavaScript(`(() => {
                    const frame = document.querySelector('iframe.workspace-frame:not([hidden])');
                    return frame?.contentWindow?.location.href || location.href;
                })()`);
                if (!isLocalNavigation(url, origin)) return;
                const menu = printerMenu(await window.webContents.getPrintersAsync(), preferences, changePrinter, [[pageKey(url), 'هذه الصفحة']]);
                Menu.buildFromTemplate(menu.at(-1).submenu).popup({ window });
            } },
            { type: 'separator' },
            ...printerMenu(printers, preferences, changePrinter),
            { type: 'separator' }, { label: 'تحديث قائمة الطابعات', click: showMenu },
        ] },
        { label: 'عرض', submenu: [{ role: 'reload', label: 'إعادة تحميل' },
            { role: 'togglefullscreen', label: 'ملء الشاشة' }, { role: 'resetzoom' }, { role: 'zoomin' }, { role: 'zoomout' }] },
        { role: 'editMenu', label: 'تحرير' },
    ]));
}

/** Copies the whole local database to a file the user chooses, such as on a USB drive. */
async function backupToChosenFolder() {
    const day = new Date().toISOString().slice(0, 10);
    const { canceled, filePath } = await dialog.showSaveDialog(window, { title: 'حفظ نسخة احتياطية',
        defaultPath: `WaslaPOS-backup-${day}.sqlite`, filters: [{ name: 'WaslaPOS backup', extensions: ['sqlite'] }] });
    if (canceled || !filePath) return;
    try {
        await fs.rm(filePath + '.partial', { force: true });
        await runPhp(php, ini, [path.join(phpOptions.cwd, 'resources/desktop/backup.php'), databasePath, filePath + '.partial'], phpOptions);
        await fs.rm(filePath, { force: true });
        await fs.rename(filePath + '.partial', filePath);
        await dialog.showMessageBox(window, { type: 'info', message: 'تم حفظ النسخة الاحتياطية.', detail: filePath });
    } catch (error) {
        dialog.showErrorBox('تعذر حفظ النسخة الاحتياطية', error.message);
    }
}

/**
 * Replaces the device's data with a backup the user chooses, after a warning. The local server stops first,
 * the current data is kept in the backups folder, and the app starts again on the restored data.
 */
async function restoreFromChosenFile() {
    const { canceled, filePaths } = await dialog.showOpenDialog(window, { title: 'استرجاع نسخة احتياطية',
        properties: ['openFile'], filters: [{ name: 'WaslaPOS backup', extensions: ['sqlite'] }] });
    const chosen = filePaths?.[0];
    if (canceled || !chosen) return;
    const verify = file => runPhp(php, ini, [path.join(phpOptions.cwd, 'resources/desktop/verify-backup.php'), file], phpOptions);
    try {
        await verify(chosen);
    } catch (error) {
        dialog.showErrorBox('تعذر استرجاع النسخة الاحتياطية', error.message.replace(/^PHP exited with \d+: /, ''));
        return;
    }
    const { response } = await dialog.showMessageBox(window, { type: 'warning', noLink: true, title: 'استرجاع نسخة احتياطية',
        message: 'ستحل بيانات النسخة المختارة محل كل بيانات هذا الجهاز الآن.',
        detail: 'ما سُجّل بعد تاريخ هذه النسخة يختفي من الجهاز. تُحفظ البيانات الحالية أولاً في مجلد النسخ الاحتياطية، ثم يُعاد تشغيل البرنامج.\n\n' + chosen,
        buttons: ['استرجاع وإعادة التشغيل', 'إلغاء'], defaultId: 1, cancelId: 1 });
    if (response !== 0) return;
    closing = true;
    const stopped = server && server.exitCode === null ? new Promise(resolve => server.once('exit', resolve)) : Promise.resolve();
    stopChildren();
    await Promise.race([stopped, new Promise(resolve => setTimeout(resolve, 5000))]);
    try {
        await restoreBackup(dataRoot, databasePath, chosen, verify,
            (source, destination) => runPhp(php, ini, [path.join(phpOptions.cwd, 'resources/desktop/backup.php'), source, destination], phpOptions));
    } catch (error) {
        await dialog.showMessageBox(window, { type: 'error', title: 'تعذر استرجاع النسخة الاحتياطية',
            message: 'بقيت بيانات الجهاز كما كانت. سيُعاد تشغيل البرنامج.', detail: error.message });
    }
    app.relaunch();
    app.exit(0);
}

async function savePreferences() {
    await fs.writeFile(path.join(dataRoot, 'preferences.json'), JSON.stringify(preferences), { mode: 0o600 });
}

async function start() {
    const startupAt = Date.now();
    const bundleRoot = app.isPackaged ? process.resourcesPath : path.join(__dirname, '../../storage/app/desktop-build/stage');
    const backend = path.join(bundleRoot, 'backend');
    php = path.join(bundleRoot, 'php/php.exe');
    ini = path.join(bundleRoot, 'php/php.ini');
    window = new BrowserWindow({ width: 1440, height: 960, minWidth: 1024, minHeight: 700, show: !smokeTest,
        backgroundColor: '#f3f6fc', title: 'WaslaPOS', icon: path.join(backend, 'public/app-icon-512.png'),
        webPreferences: { preload: path.join(__dirname, 'preload.cjs'), nodeIntegration: false, contextIsolation: true, sandbox: true } });
    window.setMenu(null);
    if (!smokeTest) window.maximize();
    await window.loadFile(path.join(__dirname, 'startup.html'));
    const startupScreen = await window.webContents.executeJavaScript('!!document.querySelector("[data-startup-status]")');
    const loadingScreenMs = Date.now() - startupAt;
    const setStartupStatus = text => window.webContents.executeJavaScript(
        `document.querySelector('[data-startup-status]').textContent = ${JSON.stringify(text)}`);
    await setStartupStatus('جارٍ تجهيز بيانات التطبيق…');
    const state = await initializeData(dataRoot);
    databasePath = state.database;
    mode = await chooseMode(dataRoot, state.database, async () => {
        if (smokeTest) return process.env.WASLA_DESKTOP_MODE === 'standalone' ? 'standalone' : 'edge';
        const { response } = await dialog.showMessageBox(window, { type: 'question', title: 'WaslaPOS', noLink: true,
            message: 'كيف سيعمل البرنامج على هذا الجهاز؟',
            detail: 'مرتبط بحساب أونلاين: يبيع بدون إنترنت ويرفع العمليات إلى حسابك على waslapos.app عند الاتصال.\n\n'
                + 'مستقل بدون إنترنت: كل النظام يعمل على هذا الجهاز وحده، بدون حساب أونلاين ولا مزامنة.\n\nلا يمكن تغيير هذا الاختيار لاحقًا.',
            buttons: ['مرتبط بحساب أونلاين', 'مستقل بدون إنترنت'], defaultId: 0, cancelId: 0 });
        return response === 1 ? 'standalone' : 'edge';
    });
    const machineId = mode === 'standalone' ? await machineFingerprint(callback => execFile('reg',
        ['query', 'HKLM\\SOFTWARE\\Microsoft\\Cryptography', '/v', 'MachineGuid'], { windowsHide: true }, callback)) : '';
    const port = await reservePort();
    origin = `http://127.0.0.1:${port}`;
    const environment = buildEnvironment(process.env, dataRoot, backend, port, state.key, mode, machineId);
    centralServer = environment.BRANCH_SYNC_SERVER_URL;
    phpOptions = { cwd: backend, env: environment, onSpawn: child => {
        children.add(child);
        child.on('exit', () => children.delete(child));
    } };
    const phpLog = createWriteStream(path.join(dataRoot, 'logs/backend.log'), { flags: 'a' });
    const startChild = args => {
        const child = spawn(php, ['-c', ini, ...args], { ...phpOptions, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
        children.add(child);
        child.stdout.pipe(phpLog, { end: false });
        child.stderr.pipe(phpLog, { end: false });
        child.on('exit', () => children.delete(child));
        return child;
    };

    const backupPath = path.join(dataRoot, 'backups', `before-${app.getVersion()}.sqlite`);
    if ((await fs.stat(state.database)).size > 0 && !(await fs.stat(backupPath).catch(() => null))) {
        await setStartupStatus('جارٍ حفظ نسخة احتياطية لبياناتك…');
        await runPhp(php, ini, [path.join(backend, 'resources/desktop/backup.php'), state.database, backupPath], phpOptions);
    }
    await setStartupStatus('جارٍ تجهيز قاعدة البيانات…');
    const migrationsExecuted = await ensureMigrations(dataRoot, state.database, app.getVersion(),
        () => runPhp(php, ini, ['artisan', 'migrate', '--force', '--no-interaction'], phpOptions));
    await setStartupStatus('جارٍ تشغيل التطبيق…');
    server = startChild(['-S', `127.0.0.1:${port}`, '-t', path.join(backend, 'public'), path.join(backend, 'resources/desktop/router.php')]);
    server.on('error', error => { if (!closing) dialog.showErrorBox('WaslaPOS', error.message); });
    let ready = false;
    for (let attempt = 0; attempt < 100; attempt++) {
        if (server.exitCode !== null) throw new Error('The local server stopped. Check logs/backend.log.');
        try {
            const response = await fetch(origin + '/up', { signal: AbortSignal.timeout(1000) });
            if (response.ok) { ready = true; break; }
        } catch { /* The local server is still starting. */ }
        await new Promise(resolve => setTimeout(resolve, 200));
    }
    if (!ready) throw new Error('The local server did not start. Check logs/backend.log.');

    try { preferences = JSON.parse(await fs.readFile(path.join(dataRoot, 'preferences.json'), 'utf8')); } catch { preferences = {}; }
    const consoleErrors = [];
    if (smokeTest) window.webContents.on('console-message', details => { if (details.level === 'error') consoleErrors.push(details.message); });
    window.webContents.on('will-navigate', (event, target) => {
        if (!isLocalNavigation(target, origin)) event.preventDefault();
    });
    window.webContents.setWindowOpenHandler(({ url }) => {
        if (url === 'about:blank') return { action: 'allow', overrideBrowserWindowOptions: {
            webPreferences: { nodeIntegration: false, contextIsolation: true, sandbox: true },
        } };
        if (url.startsWith('https://')) shell.openExternal(url);
        return { action: 'deny' };
    });
    window.webContents.on('did-create-window', child => {
        child.webContents.on('will-navigate', (event, target) => {
            if (!isLocalNavigation(target, origin) && target !== 'about:blank') event.preventDefault();
        });
        child.webContents.setWindowOpenHandler(() => ({ action: 'deny' }));
    });
    const printBridge = await fs.readFile(path.join(__dirname, 'print-bridge.js'), 'utf8');
    window.webContents.on('dom-ready', () => {
        window.webContents.executeJavaScript(printBridge).catch(() => {});
    });
    ipcMain.handle('wasla:print', async (event, request) => {
        if (event.sender !== window.webContents || !isLocalNavigation(event.senderFrame.url, origin)) throw new Error('Printing is unavailable.');
        return printSnapshot({ BrowserWindow, owner: window, origin, preferences, request });
    });
    ipcMain.handle('wasla:print-pdf', async (event, request) => {
        // The local app and the central window may each print their own documents, never another origin's.
        const fromLocal = event.sender === window.webContents && isLocalNavigation(event.senderFrame.url, origin);
        const fromCentral = centralWindow && !centralWindow.isDestroyed() && event.sender === centralWindow.webContents
            && isCentralNavigation(event.senderFrame.url, centralServer);
        if (!fromLocal && !fromCentral) throw new Error('Printing is unavailable.');
        const file = await savePdfForPrinting({ session: event.sender.session, origin: fromLocal ? origin : new URL(centralServer).origin,
            folder: path.join(dataRoot, 'printouts'), request });
        const error = await shell.openPath(file);
        if (error) throw new Error(error);
        return true;
    });
    ipcMain.handle('wasla:open-central', async (event, target) => {
        if (event.sender !== window.webContents || !isLocalNavigation(event.senderFrame.url, origin)) throw new Error('Unavailable.');
        const url = centralUrl(centralServer, target);
        if (!(await centralReachable(net.fetch, centralServer))) throw new Error('offline');
        await openCentralWindow(url);
        return true;
    });
    // Laravel writes this marker while operations wait to be uploaded. Checking it avoids starting PHP every
    // ten seconds for an empty queue; the first round after start-up always runs, for queues from older versions.
    const pendingUploadMarker = path.join(dataRoot, 'storage/app/branch-sync-pending');
    let firstUpload = true;
    const synchronize = createSyncRunner(
        async () => {
            if (closing) return;
            const pending = firstUpload || await fs.access(pendingUploadMarker).then(() => true, () => false);
            firstUpload = false;
            if (pending) await runPhp(php, ini, ['artisan', 'branch-sync:push', '--no-interaction'], phpOptions);
        },
        () => closing ? undefined : runPhp(php, ini, ['artisan', 'branch-sync:pull', '--no-interaction'], phpOptions),
        error => phpLog.write(error.message + '\n'),
    );
    // A standalone device has no server to upload to or download from.
    const synchronizes = mode === 'edge';
    synchronizeNow = async () => {
        if (!closing && synchronizes) await synchronize(true);
    };
    let downloadAfterLogin = true;
    window.webContents.on('did-finish-load', () => {
        const target = window.webContents.getURL();
        if (!isLocalNavigation(target, origin)) return;
        const pathname = new URL(target).pathname;
        if (pathname === '/login') downloadAfterLogin = true;
        else if (downloadAfterLogin && /^\/dashboard(\/|$)/.test(pathname)) {
            downloadAfterLogin = false;
            void synchronizeNow();
        }
    });
    // Uploads are checked every 10 seconds. The full catalog (every product, price and customer) is downloaded
    // every 15 minutes; while online, the point of sale already refreshes the products the cashier looks up.
    // The day's local backup is refreshed at start-up and every hour.
    const backup = () => backupToday(dataRoot, destination =>
        runPhp(php, ini, [path.join(backend, 'resources/desktop/backup.php'), state.database, destination], phpOptions))
        .catch(error => phpLog.write('Daily backup failed: ' + error.message + '\n'));
    void backup();
    let ticks = 0;
    syncTimer = setInterval(async () => {
        ticks++;
        if (!closing && ticks % 360 === 0) void backup();
        if (!closing && synchronizes) await synchronize(ticks % 90 === 0);
    }, 10000);
    await setStartupStatus('جارٍ فتح نقطة البيع…');
    await window.loadURL(origin + '/dashboard/pos');
    const applicationReadyMs = Date.now() - startupAt;
    if (smokeTest) {
        await showMenu();
        const details = await window.webContents.executeJavaScript(`({
            title: document.title, loginForm: !!document.querySelector('input[name="email"]'),
            action: document.querySelector('form')?.action,
            styles: [...document.querySelectorAll('link[rel="stylesheet"]')].map(link => link.href),
            loginProgress: !!document.querySelector('[data-login-progress][data-login-bound="true"]'),
            text: document.body.innerText.slice(0, 500)
        })`);
        if (!details.loginForm || !details.action?.startsWith(origin)) throw new Error('The packaged login form did not load correctly.');
        const printerSettings = Menu.getApplicationMenu().items.find(item => item.label === 'الطابعة')
            ?.submenu.items.map(item => item.label).filter(Boolean) || [];
        await fs.writeFile(path.join(dataRoot, 'smoke-result.json'), JSON.stringify({ ...details, consoleErrors,
            appVersion: app.getVersion(), printerSettings, database: state.database,
            startupScreen, loadingScreenMs, applicationReadyMs, migrationsExecuted }, null, 2));
        await fs.writeFile(path.join(dataRoot, 'smoke-login.png'), (await window.webContents.capturePage()).toPNG());
        app.quit();
    } else {
        void showMenu().catch(error => phpLog.write(error.message + '\n'));
    }
}

if (!singleInstance) app.quit();
else {
    app.on('second-instance', () => { if (window) { if (window.isMinimized()) window.restore(); window.focus(); } });
    app.whenReady().then(start).catch(async error => {
        await fs.mkdir(path.join(dataRoot, 'logs'), { recursive: true });
        await fs.writeFile(path.join(dataRoot, 'logs/startup-error.log'), error.stack || error.message);
        if (!smokeTest) dialog.showErrorBox('تعذر تشغيل WaslaPOS', error.message + '\n' + dataRoot);
        stopChildren();
        app.exit(1);
    });
    app.on('before-quit', () => { closing = true; stopChildren(); });
    app.on('window-all-closed', () => app.quit());
}
