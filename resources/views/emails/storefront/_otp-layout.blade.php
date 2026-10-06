{{--
    Shared skeleton for the three storefront OTP emails. Inline styles only —
    kept deliberately plain (this ships over MAIL_MAILER=log for now, not a
    real inbox) rather than a full marketing-email build.
--}}
<div style="background:#050505;padding:32px 16px;font-family:Arial,Helvetica,sans-serif;">
    <div style="max-width:420px;margin:0 auto;background:#241242;border:1px solid rgba(159,60,255,0.3);border-radius:14px;padding:32px;color:#f3ecff;">
        <p style="margin:0 0 4px;font-size:0.75rem;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#ffe08a;">DigVault</p>
        <h1 style="margin:0 0 16px;font-size:1.25rem;color:#f3ecff;">{{ $heading }}</h1>
        <p style="margin:0 0 24px;color:#b9a8d4;line-height:1.6;">{{ $intro }}</p>

        <p style="margin:0 0 24px;text-align:center;font-size:2.1rem;font-weight:800;letter-spacing:0.35em;color:#f1c74a;background:#150826;border-radius:10px;padding:18px 8px;">
            {{ $code }}
        </p>

        <p style="margin:0;color:#b9a8d4;font-size:0.85rem;line-height:1.6;">
            {{ __('This code expires in 10 minutes. If you did not request it, you can safely ignore this email.') }}
        </p>
    </div>
</div>
