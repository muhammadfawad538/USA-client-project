<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Settings;
use App\Services\Settings\CredentialRegistry;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PragmaRX\Google2FA\Google2FA as Google2FAEngine;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Writer;

class SettingsController extends Controller
{
    /**
     * Display the configuration settings page.
     */
    public function index(): View
    {
        $stored = Settings::whereIn('key', array_merge(
            CredentialRegistry::allKeys(),
            ['g2g_webhook_path', 'g2g_webhook_secret'],
        ))->get()->keyBy('key');

        $sections = [];

        foreach (CredentialRegistry::sections() as $name => $section) {
            foreach ($section['fields'] as $key => $field) {
                $setting = $stored->get($key);
                $value   = $setting?->plainValue();

                // A secret is described, never handed back. Rendering it into the page
                // would put every credential in the browser history and any proxy log
                // in between, which defeats encrypting them at rest.
                $section['fields'][$key]['value']  = ($field['secret'] ?? false) ? '' : (string) $value;
                $section['fields'][$key]['status'] = $this->describe($key, $value);
            }

            $sections[$name] = $section;
        }

        $webhookSecret = $stored->get('g2g_webhook_secret')?->plainValue();

        return view('admin.settings.index', [
            'sections'                  => $sections,
            'g2g_webhook_path'          => $stored->get('g2g_webhook_path')?->plainValue() ?? '',
            'g2g_webhook_secret_status' => $this->describe('g2g_webhook_secret', $webhookSecret),
            'two_factor'                => $this->getTwoFactorDetails(),
        ]);
    }

    /**
     * How a credential is shown without showing it.
     *
     * Enough to tell "the right key is in place" from "someone saved the wrong one",
     * which is the only question this screen has to answer after a rotation.
     */
    private function describe(string $key, ?string $value): array
    {
        if ($value === null || $value === '') {
            $fromEnv = $this->deployedDefault($key);

            return $fromEnv
                ? ['state' => 'inherited', 'label' => 'Using the deployed value']
                : ['state' => 'unset', 'label' => 'Not set'];
        }

        $hint = strlen($value) >= 8 ? '••••'.substr($value, -4) : '••••';

        return ['state' => 'set', 'label' => 'Saved '.$hint];
    }

    /**
     * Whether the deployed configuration already supplies this key.
     *
     * Mirrors the connectors' own resolution, `{supplier}_{path}` over
     * `services.{supplier}.{path}`, so the screen reports what a call would actually
     * use rather than only what this table happens to hold.
     */
    private function deployedDefault(string $key): bool
    {
        $path = CredentialRegistry::configPathFor($key);

        return $path !== null && ! empty(config('services.'.$path));
    }

    /**
     * Update configuration settings globally.
     *
     * Two rules run through all of this. A blank secret means "leave it alone", so
     * saving a section does not wipe the keys it did not render. A blank plain field
     * means "clear it", which falls the connector back to the deployed default rather
     * than stranding it on a value nobody can see.
     */
    public function update(Request $request): JsonResponse
    {
        $section = (string) $request->input('_section');

        if ($section === 'g2g_webhook') {
            return $this->updateWebhook($request);
        }

        $definition = CredentialRegistry::section($section);

        if ($definition === null) {
            return response()->json(['status' => 'error', 'message' => 'Invalid form section submitted.'], 422);
        }

        $rules = [];

        foreach ($definition['fields'] as $key => $field) {
            $rules[$key] = $field['rule'] ?? 'nullable|string|max:500';
        }

        $validated = $request->validate($rules);

        try {
            DB::transaction(function () use ($definition, $validated) {
                foreach ($definition['fields'] as $key => $field) {
                    $value  = isset($validated[$key]) ? trim((string) $validated[$key]) : '';
                    $secret = $field['secret'] ?? false;

                    if ($secret && $value === '') {
                        continue;   // not submitted is not the same as cleared
                    }

                    Settings::put($key, $value === '' ? null : $value, $definition['title'].' - '.$field['label']);
                }
            });

            return response()->json([
                'status'  => 'success',
                'message' => $definition['title'].' credentials saved. They take effect on the next call, with no deploy needed.',
            ], 200);
        } catch (Exception $e) {
            Log::error('Settings Update Failed: '.$e->getMessage(), ['section' => $section]);

            return response()->json(['status' => 'error', 'message' => 'Failed to save configuration settings.'], 500);
        }
    }

    /**
     * The G2G callback URL and its signing secret.
     *
     * Kept apart from the credential sections because this value is not just stored,
     * it is signed over: G2G's HMAC is computed across the callback URL, the seller
     * ID and the timestamp, so what is saved here has to be character for character
     * the URL registered in the G2G portal. Anything else and every incoming order
     * fails signature verification.
     *
     * The screen used to offer a "generate route" button that replaced the trailing
     * segment with a random string. The application serves exactly one webhook route,
     * /api/webhooks/g2g/orders, so pressing it produced a URL that both 404s and
     * breaks the signature. It is gone, and the field is validated as a full URL.
     */
    private function updateWebhook(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'g2g_webhook_path'   => 'required|url|max:255',
            'g2g_webhook_secret' => 'nullable|string|max:500',
        ]);

        $url = rtrim(trim($validated['g2g_webhook_path']), '/');

        if (! str_ends_with($url, '/api/webhooks/g2g/orders')) {
            return response()->json([
                'status'  => 'error',
                'message' => 'That is not a URL this application answers on. It must end with /api/webhooks/g2g/orders.',
            ], 422);
        }

        try {
            DB::transaction(function () use ($validated, $url) {
                Settings::put('g2g_webhook_path', $url, 'G2G callback URL, signed as part of the webhook HMAC');

                $secret = trim((string) ($validated['g2g_webhook_secret'] ?? ''));

                if ($secret !== '') {
                    Settings::put('g2g_webhook_secret', $secret, 'G2G webhook signing secret');
                }
            });

            return response()->json([
                'status'   => 'success',
                'message'  => 'Webhook settings saved.',
                'g2g_path' => $url,
            ], 200);
        } catch (Exception $e) {
            Log::error('Settings Update Failed: '.$e->getMessage(), ['section' => 'g2g_webhook']);

            return response()->json(['status' => 'error', 'message' => 'Failed to save configuration settings.'], 500);
        }
    }

    public function toggleTwoFactor(Request $request): JsonResponse
    {
        $user = auth()->user();
        $enabled = $request->input('enabled') == 1;

        if ($enabled) {
            if (!$user->google2fa_secret) {
                $google2fa = new Google2FAEngine();
                $user->google2fa_secret = $google2fa->generateSecretKey();
            }
            $user->google2fa_enabled = 1; 
            $user->save();
            $qrData = $this->generateQrData($user);

            return response()->json([
                'status' => 'success',
                'message' => 'Two-Factor Authentication has been enabled successfully for your account.',
                'qr_code' => $qrData['qr_code'],
                'secret_key' => $qrData['secret_key']
            ]);
        } else {
            $user->google2fa_enabled = 0;
            $user->save();
            return response()->json([
                'status' => 'success', 
                'message' => 'Two-Factor Authentication has been disabled for your account.'
            ]);
        }
    }

    private function generateQrData($user)
    {
        $google2fa = new Google2FAEngine();
        $secretKey = $user->google2fa_secret ?: $google2fa->generateSecretKey();
        $qrCodeUrl = $google2fa->getQRCodeUrl('DigVault', $user->email, $secretKey);

        $renderer = new ImageRenderer(new RendererStyle(140), new SvgImageBackEnd());
        $writer = new Writer($renderer);
        $qrCodeSvg = $writer->writeString($qrCodeUrl);

        return ['qr_code' => $qrCodeSvg, 'secret_key' => $secretKey];
    }

    public function getTwoFactorDetails()
    {
        $user = auth()->user();
        $qrData = $this->generateQrData($user);

        return [
            'two_factor_enabled' => (bool)$user->google2fa_enabled,
            'two_factor_secret' => $qrData['secret_key'],
            'qrCodeSvg' => $qrData['qr_code']
        ];
    }
}