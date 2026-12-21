{{--
    For the store owner and system administrators only (the same users App\Http\Middleware\ServerTiming times):
    a small corner badge with how long the server took on the last page or click, split into database and PHP,
    so a slow page can be told apart from a slow connection. It reads the Server-Timing header of every request.
--}}
@auth
    @if (auth()->user()->isTenantOwner() || auth()->user()->isSaaSAdmin())
        @persist('server-timing-badge')
            <div
                data-server-timing-badge
                dir="ltr"
                hidden
                title="وقت السيرفر لآخر طلب: الكل · قاعدة البيانات (عدد الاستعلامات) · PHP"
                class="pointer-events-none fixed bottom-2 left-2 z-[9999] rounded-md bg-zinc-900/80 px-2 py-1 font-mono text-[11px] text-white shadow"
            ></div>
            <script>
                (() => {
                    if (window.waslaServerTimingObserver || ! ('PerformanceObserver' in window)) {
                        return;
                    }

                    const show = (entry) => {
                        const timings = Object.fromEntries((entry.serverTiming || []).map((timing) => [timing.name, timing]));
                        if (! timings.total) {
                            return;
                        }

                        const badge = document.querySelector('[data-server-timing-badge]');
                        if (! badge) {
                            return;
                        }

                        const total = timings.total.duration;
                        const queries = (timings.db?.description || '').replace(/\D+/g, '');
                        badge.textContent = `${Math.round(total)}ms · DB ${Math.round(timings.db?.duration || 0)}ms (${queries || 0}) · PHP ${Math.round(timings.php?.duration || 0)}ms`;
                        badge.style.backgroundColor = total < 300 ? 'rgba(21, 128, 61, .85)' : (total < 1000 ? 'rgba(180, 83, 9, .85)' : 'rgba(185, 28, 28, .85)');
                        badge.hidden = false;
                    };

                    window.waslaServerTimingObserver = new PerformanceObserver((list) => list.getEntries().forEach(show));
                    window.waslaServerTimingObserver.observe({ type: 'navigation', buffered: true });
                    window.waslaServerTimingObserver.observe({ type: 'resource', buffered: false });
                })();
            </script>
        @endpersist
    @endif
@endauth
