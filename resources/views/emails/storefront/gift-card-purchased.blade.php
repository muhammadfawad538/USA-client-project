<div style="background:#050505;padding:32px 16px;font-family:Arial,Helvetica,sans-serif;">
    <div style="max-width:420px;margin:0 auto;background:#241242;border:1px solid rgba(159,60,255,0.3);border-radius:14px;padding:32px;color:#f3ecff;">
        <p style="margin:0 0 4px;font-size:0.75rem;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#ffe08a;">DigVault</p>
        <h1 style="margin:0 0 16px;font-size:1.25rem;color:#f3ecff;">
            {{ __(':name sent you a gift card!', ['name' => $purchaserName]) }}
        </h1>

        @if ($message)
            <p style="margin:0 0 20px;color:#f3ecff;line-height:1.6;font-style:italic;">
                &ldquo;{{ $message }}&rdquo;
            </p>
        @endif

        <p style="margin:0 0 8px;color:#b9a8d4;line-height:1.6;">
            {{ __('Redeemable for anything on DigVault.') }}
        </p>

        <p style="margin:0 0 8px;text-align:center;font-size:1.6rem;font-weight:800;color:#f1c74a;">
            {{ number_format($amount, 2) }} {{ $currency }}
        </p>

        <p style="margin:0 0 24px;text-align:center;font-size:1.5rem;font-weight:800;letter-spacing:0.15em;color:#f1c74a;background:#150826;border-radius:10px;padding:18px 8px;word-break:break-all;">
            {{ $code }}
        </p>

        <p style="margin:0;color:#b9a8d4;font-size:0.85rem;line-height:1.6;">
            {{ __('Keep this code safe — it will not be sent again. Check its balance any time at digvault.') }}
        </p>
    </div>
</div>
