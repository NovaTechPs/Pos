<div class="rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 shadow-sm">

    {{-- عنوان البطاقة والحالة --}}
    <div class="flex items-center justify-between">

        <div>
            <div class="text-xs font-black text-(--ui-text)">
                الصندوق والشيفت
            </div>

            <div class="mt-0.5 text-xs text-(--ui-text-muted)">
                الحالة مرتبطة بالمستخدم والفرع الحالي
            </div>
        </div>

        @if ($this->activeShift())
            <span class="rounded-full bg-(--ui-success-soft) px-2.5 py-1 text-xs font-black text-(--ui-success-text)">
                ● مفتوح
            </span>
        @else
            <span class="rounded-full bg-(--ui-danger-soft) px-2.5 py-1 text-xs font-black text-(--ui-danger-text)">
                ● مغلق
            </span>
        @endif

    </div>


    {{-- بيانات الشيفت --}}
    @if ($this->activeShift())

        <div class="mt-3 grid grid-cols-2 gap-2">

            {{-- رقم الشيفت --}}
            <div class="rounded-lg bg-(--ui-surface-alt) p-2.5">

                <div class="text-xs font-bold text-(--ui-text-muted)">
                    رقم الشيفت
                </div>

                <div class="mt-1 font-mono text-sm font-black text-(--ui-text)">
                    {{ $this->activeShift()?->id ?? '—' }}
                </div>

            </div>


            {{-- الرصيد الافتتاحي --}}
            <div class="rounded-lg bg-(--ui-surface-alt) p-2.5">

                <div class="text-xs font-bold text-(--ui-text-muted)">
                    الرصيد الافتتاحي
                </div>

                <div class="mt-1 font-mono text-sm font-black text-(--ui-text)">
                    {{ number_format((float) ($this->activeShift()?->opening_cash ?? 0), 2) }}
                </div>

            </div>


            {{-- إجمالي البيع --}}
            <div class="rounded-lg bg-(--ui-success-soft) p-2.5">

                <div class="text-xs font-bold text-(--ui-success-text)">
                    إجمالي البيع
                </div>

                <div class="mt-1 font-mono text-sm font-black text-(--ui-success-text)">
                    {{ number_format((float) ($this->activeShift()?->live_total_sales ?? 0), 2) }}
                </div>

            </div>


            {{-- إجمالي المرتجع --}}
            <div class="rounded-lg bg-(--ui-danger-soft) p-2.5">

                <div class="text-xs font-bold text-(--ui-danger-text)">
                    إجمالي المرتجع
                </div>

                <div class="mt-1 font-mono text-sm font-black text-(--ui-danger-text)">
                    {{ number_format((float) ($this->activeShift()?->live_total_returns ?? 0), 2) }}
                </div>

            </div>


            {{-- الكاش المتوقع --}}
            <div class="col-span-2 rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) p-3">

                <div class="flex items-center justify-between">

                    <div>

                        <div class="text-xs font-bold text-(--ui-primary-text)">
                            الكاش المتوقع
                        </div>

                        <div class="mt-1 text-xs text-(--ui-primary-text)">
                            الافتتاحي + المقبوضات النقدية − المدفوعات النقدية
                        </div>

                    </div>

                    <div class="font-mono text-lg font-black text-(--ui-primary-text)">
                        {{ number_format((float) ($this->activeShift()?->live_expected_cash ?? 0), 2) }}
                    </div>

                </div>

            </div>

        </div>

    @endif

</div>
