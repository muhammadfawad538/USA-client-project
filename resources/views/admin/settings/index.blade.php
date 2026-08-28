@extends('layouts.admin')
@section('title', 'Settings')
@section('content')
    <style>
        :root {
            --saas-bg: #f8fafc;
            --saas-card-bg: #ffffff;
            --saas-border: #e2e8f0;
            --saas-text-main: #0f172a;
            --saas-text-muted: #64748b;
            --saas-primary: #0f172a;
            --saas-accent: #6366f1;
        }

        .saas-row {
            display: grid;
            grid-template-columns: 320px 1fr;
            gap: 3rem;
            margin-bottom: 3.5rem;
            border-bottom: 1px solid var(--saas-border);
            padding-bottom: 3.5rem;
        }

        @media (max-width: 992px) {
            .saas-row {
                grid-template-columns: 1fr;
                gap: 1.5rem;
            }
        }

        .saas-sidebar-info h5 {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--saas-text-main);
            margin-bottom: 0.5rem;
        }

        .saas-sidebar-info p {
            font-size: 0.875rem;
            color: var(--saas-text-muted);
            line-height: 1.5;
        }

        .saas-card {
            background: var(--saas-card-bg);
            border: 1px solid var(--saas-border);
            border-radius: 12px;
            box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
        }

        .saas-body {
            padding: 2rem;
            display: flex;
            flex-direction: column;
            gap: 1.75rem;
        }

        .saas-field-row {
            display: grid;
            grid-template-columns: 240px 1fr;
            gap: 2rem;
            align-items: start;
        }

        @media (max-width: 768px) {
            .saas-field-row {
                grid-template-columns: 1fr;
                gap: 0.5rem;
            }
        }

        .saas-label {
            font-size: 0.815rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--saas-text-main);
            margin-bottom: 0.25rem;
        }

        .saas-desc {
            font-size: 0.75rem;
            color: var(--saas-text-muted);
            line-height: 1.4;
        }

        .saas-input {
            width: 100%;
            border: 1px solid var(--saas-border);
            border-radius: 8px;
            padding: 0.625rem 0.875rem;
            font-size: 0.9rem;
            color: var(--saas-text-main);
            background: #ffffff;
            transition: all 0.2s ease;
            outline: none;
        }

        .saas-input:focus {
            border-color: var(--saas-accent);
            box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.1);
        }

        .saas-input-group {
            position: relative;
            display: flex;
            align-items: center;
            width: 100%;
        }

        .saas-input-addon-btn {
            position: absolute;
            right: 12px;
            background: none;
            border: none;
            color: var(--saas-text-muted);
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.85rem;
            padding: 4px 6px;
            border-radius: 4px;
            z-index: 5;
        }

        .saas-footer {
            background: #f8fafc;
            border-top: 1px solid var(--saas-border);
            padding: 1rem 2rem;
            display: flex;
            justify-content: flex-end;
            border-bottom-left-radius: 12px;
            border-bottom-right-radius: 12px;
        }

        .saas-btn {
            background: var(--saas-primary);
            color: #ffffff;
            border: 1px solid transparent;
            border-radius: 6px;
            padding: 0.5rem 1.25rem;
            font-size: 0.875rem;
            font-weight: 500;
            cursor: pointer;
        }

        .saas-switch-container {
            display: inline-flex;
            align-items: center;
            position: relative;
            cursor: pointer;
            user-select: none;
        }

        .saas-switch-input {
            opacity: 0;
            width: 0;
            height: 0;
            position: absolute;
        }

        .saas-switch-slider {
            position: relative;
            display: inline-block;
            width: 46px;
            height: 24px;
            background-color: #cbd5e1;
            border-radius: 99px;
            transition: all 0.3s;
        }

        .saas-switch-slider:before {
            position: absolute;
            content: "";
            height: 18px;
            width: 18px;
            left: 3px;
            bottom: 3px;
            background-color: #ffffff;
            border-radius: 50%;
            transition: all 0.3s;
        }

        .saas-switch-input:checked+.saas-switch-slider {
            background-color: #10b981;
        }

        .saas-switch-input:checked+.saas-switch-slider:before {
            transform: translateX(22px);
        }

        .saas-input-fusion-group {
            display: flex;
            align-items: center;
            width: 100%;
            border: 1px solid var(--saas-border);
            border-radius: 8px;
            background: #ffffff;
            transition: all 0.2s ease;
            overflow: hidden;
        }

        .saas-input-fusion-group:focus-within {
            border-color: var(--saas-accent);
            box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.1);
        }

        .saas-input-prefix-label {
            background: #f8fafc;
            border-right: 1px solid var(--saas-border);
            color: var(--saas-text-muted);
            padding: 0.625rem 0.875rem;
            font-size: 0.85rem;
            font-family: monospace;
            user-select: none;
            white-space: nowrap;
            height: 100%;
            display: flex;
            align-items: center;
        }

        .saas-input-fusion-field {
            flex: 1;
            border: none !important;
            background: transparent !important;
            padding: 0.625rem 0.875rem;
            font-size: 0.9rem;
            font-family: monospace;
            color: var(--saas-text-main);
            outline: none;
            width: 100%;
        }

        .saas-bottom-action-row {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 12px;
            margin-top: 0.5rem;
        }

        .saas-action-link-btn {
            background: none;
            border: none;
            color: var(--saas-text-muted);
            font-size: 0.8rem;
            font-weight: 500;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2px 4px;
            transition: all 0.15s;
            text-decoration: none;
        }

        .saas-action-link-btn:hover {
            color: var(--saas-text-main);
        }

        .saas-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 0.72rem;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 99px;
            margin-top: 6px;
            font-family: monospace;
        }

        .saas-status-set {
            background: #ecfdf5;
            color: #047857;
        }

        .saas-status-inherited {
            background: #eff6ff;
            color: #1d4ed8;
        }

        .saas-status-unset {
            background: #f1f5f9;
            color: #64748b;
        }
    </style>

    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-cpu',
            'title' => 'System Architecture',
            'subtitle' =>
                'Configure middleware pipelines, routing modules, cryptographic access authorization, and secure realtime event webhooks.',
        ])
    </div>

    <div class="row justify-content-center mt-4">
        <div class="col-xl-10 col-lg-12">
            <div class="saas-row">
                <div class="saas-sidebar-info">
                    <h5>2FA Authentication</h5>
                    <p>Enhance your account security by enabling Two-Factor Authentication dynamically.</p>
                </div>
                <div class="saas-form-area">
                    <div class="saas-card">
                        <div class="saas-body">
                            <div class="saas-field-row" style="align-items: center;">
                                <div>
                                    <label class="saas-label">Enable Two-Factor Security</label>
                                    <span class="saas-desc">Activate time-based one-time password (TOTP)
                                        authorization.</span>
                                </div>
                                <div class="saas-field-control" style="display: flex; justify-content: flex-end;">
                                    <label class="saas-switch-container">
                                        <input type="checkbox" id="two_factor_toggle_btn" value="1"
                                            class="saas-switch-input"
                                            {{ $two_factor['two_factor_enabled'] ? 'checked' : '' }}>
                                        <span class="saas-switch-slider"></span>
                                    </label>
                                </div>
                            </div>

                            <div id="two_factor_live_block" class="border-top pt-4"
                                style="display: {{ $two_factor['two_factor_enabled'] ? 'block' : 'none' }};">
                                <div class="saas-field-row">
                                    <div>
                                        <label class="saas-label">Scan Authenticator QR</label>
                                        <span class="saas-desc">Scan this code with Google Authenticator or Authy.</span>
                                    </div>
                                    <div class="saas-field-control">
                                        <div class="d-flex align-items-start gap-4 flex-wrap">
                                            <div id="live_qr_holder"
                                                style="background: #ffffff; padding: 12px; border: 1px solid var(--saas-border); border-radius: 12px;">
                                                {!! $two_factor['qrCodeSvg'] !!}
                                            </div>
                                            <div style="flex: 1; min-width: 200px;">
                                                <label class="saas-label"
                                                    style="font-size: 0.75rem; color: var(--saas-text-muted);">Manual Entry
                                                    Setup Key</label>
                                                <div class="saas-input-group mt-1">
                                                    <input type="text" id="live_secret_input"
                                                        class="saas-input text-secondary"
                                                        style="background: #f8fafc; padding-right: 80px; font-family: monospace;"
                                                        value="{{ $two_factor['two_factor_secret'] }}" readonly>
                                                    <button class="saas-input-addon-btn copy-btn" type="button"
                                                        data-target="#live_secret_input">
                                                        <i class="bi bi-clipboard"></i> <span>Copy</span>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            @foreach ($sections as $sectionName => $section)
                <div class="saas-row">
                    <div class="saas-sidebar-info">
                        <h5>{{ $section['title'] }}</h5>
                        <p>{{ $section['blurb'] }}</p>
                    </div>
                    <div class="saas-form-area">
                        <form class="settings-form" action="{{ route('admin.settings.update') }}" method="POST">
                            @csrf
                            <input type="hidden" name="_section" value="{{ $sectionName }}">
                            <div class="saas-card">
                                <div class="saas-body">
                                    @foreach ($section['fields'] as $key => $field)
                                        <div class="saas-field-row @if (!$loop->first) border-top pt-4 @endif">
                                            <div>
                                                <label class="saas-label" for="{{ $key }}">{{ $field['label'] }}</label>
                                                <span class="saas-desc">{{ $field['help'] }}</span>
                                                <div>
                                                    <span class="saas-status-pill saas-status-{{ $field['status']['state'] }}">
                                                        {{ $field['status']['label'] }}
                                                    </span>
                                                </div>
                                            </div>
                                            <div class="saas-field-control">
                                                @if (!empty($field['secret']))
                                                    <div class="saas-input-group">
                                                        <input type="password" id="{{ $key }}" name="{{ $key }}"
                                                            class="saas-input" style="padding-right: 45px;"
                                                            autocomplete="new-password" value=""
                                                            placeholder="Leave blank to keep the current one">
                                                        <button class="saas-input-addon-btn toggle-password" type="button"
                                                            data-target="{{ $key }}">
                                                            <i class="bi bi-eye"></i>
                                                        </button>
                                                    </div>
                                                @else
                                                    <input type="text" id="{{ $key }}" name="{{ $key }}"
                                                        class="saas-input" value="{{ $field['value'] }}"
                                                        placeholder="{{ $field['placeholder'] ?? '' }}">
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                                <div class="saas-footer">
                                    <button type="submit" class="saas-btn">Save changes</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            @endforeach

            <div class="saas-row border-0 mb-0 pb-0">
                <div class="saas-sidebar-info">
                    <h5>G2G webhook</h5>
                    <p>Where G2G sends orders, and the secret that proves they came from G2G. The URL is part of what the
                        signature is calculated over, so it has to match the one registered in your G2G profile exactly.</p>
                </div>
                <div class="saas-form-area">
                    <form id="g2gWebhookSettingsForm" class="settings-form" action="{{ route('admin.settings.update') }}"
                        method="POST">
                        @csrf
                        <input type="hidden" name="_section" value="g2g_webhook">
                        <div class="saas-card">
                            <div class="saas-body">
                                <div class="saas-field-row">
                                    <div>
                                        <label class="saas-label">Callback URL</label>
                                        <span class="saas-desc">Paste the same URL you entered in the G2G portal. This
                                            application only answers on /api/webhooks/g2g/orders.</span>
                                    </div>
                                    <div class="saas-field-control">
                                        <div class="saas-input-group">
                                            <input type="text" id="g2g_webhook_path" name="g2g_webhook_path"
                                                class="saas-input" style="padding-right: 80px; font-family: monospace;"
                                                value="{{ $g2g_webhook_path }}"
                                                placeholder="{{ url('/api/webhooks/g2g/orders') }}">
                                            <button class="saas-input-addon-btn copy-btn" type="button"
                                                data-target="#g2g_webhook_path">
                                                <i class="bi bi-clipboard"></i> <span>Copy</span>
                                            </button>
                                        </div>
                                        <div class="saas-bottom-action-row">
                                            <button type="button" class="saas-action-link-btn" id="btnUseThisServerUrl">
                                                <i class="bi bi-arrow-return-left"></i> Use this server's URL
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <div class="saas-field-row border-top pt-4">
                                    <div>
                                        <label class="saas-label">Signing secret</label>
                                        <span class="saas-desc">Used to verify the g2g-signature header on every incoming
                                            order.</span>
                                        <div>
                                            <span
                                                class="saas-status-pill saas-status-{{ $g2g_webhook_secret_status['state'] }}">
                                                {{ $g2g_webhook_secret_status['label'] }}
                                            </span>
                                        </div>
                                    </div>
                                    <div class="saas-field-control">
                                        <div class="saas-input-group">
                                            <input type="password" id="g2g_webhook_secret" name="g2g_webhook_secret"
                                                class="saas-input" style="padding-right: 45px;" value=""
                                                autocomplete="new-password"
                                                placeholder="Leave blank to keep the current one">
                                            <button class="saas-input-addon-btn toggle-password" type="button"
                                                data-target="g2g_webhook_secret">
                                                <i class="bi bi-eye"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>

                            </div>
                            <div class="saas-footer">
                                <button type="submit" class="saas-btn">Save changes</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

        </div>
    </div>
@endsection

@push('scripts')
    <script>
        $(document).ready(function() {
            document.querySelectorAll('.toggle-password').forEach(btn => {
                btn.addEventListener('click', function() {
                    const input = document.getElementById(this.getAttribute('data-target'));
                    const icon = this.querySelector('i');
                    if (input.type === 'password') {
                        input.type = 'text';
                        icon.classList.replace('bi-eye', 'bi-eye-slash');
                    } else {
                        input.type = 'password';
                        icon.classList.replace('bi-eye-slash', 'bi-eye');
                    }
                });
            });

            document.querySelectorAll('.copy-btn').forEach(btn => {
                btn.addEventListener('click', function() {
                    const input = document.querySelector(this.getAttribute('data-target'));
                    if (!input || !input.value) {
                        showError('Empty Segment!',
                            'Please generate or define a routing suffix token first.');
                        return;
                    }

                    navigator.clipboard.writeText(input.value);

                    const icon = this.querySelector('i');
                    const txt = this.querySelector('span');

                    let oldText = txt ? txt.textContent : '';
                    let oldIconClass = icon ? icon.className : '';

                    if (txt) txt.textContent = 'Copied!';
                    if (icon) icon.className = 'bi bi-check-all text-success fw-bold';

                    this.classList.add('animate__animated', 'animate__pulse');
                    this.style.borderColor = '#10b981';
                    this.style.color = '#10b981';

                    setTimeout(() => {
                        if (txt) txt.textContent = oldText;
                        if (icon) icon.className = oldIconClass;

                        this.classList.remove('animate__animated', 'animate__pulse');
                        this.style.borderColor = '';
                        this.style.color = '';
                    }, 1800);
                });
            });

            // The application serves one webhook route, so this fills in the URL for
            // this host rather than inventing a path that would not resolve.
            $('#btnUseThisServerUrl').on('click', function() {
                $('#g2g_webhook_path').val("{{ url('/api/webhooks/g2g/orders') }}");
            });

            $('.settings-form').on('submit', function(e) {
                e.preventDefault();
                let form = $(this);
                let button = form.find('button[type=submit]');
                let original = button.text();
                button.prop('disabled', true).text('Saving...');

                $.ajax({
                    url: form.attr('action'),
                    method: form.attr('method'),
                    data: form.serialize(),
                    success: function(res) {
                        if (res.status === 'success') {
                            // Secrets are write-only here, so clear the boxes rather
                            // than leaving a typed key sitting on screen.
                            form.find('input[type=password]').val('');
                            showSuccess('Saved', res.message || 'Settings updated.');
                        }
                    },
                    error: function(xhr) {
                        let errorMsg = xhr.responseJSON?.message ||
                            Object.values(xhr.responseJSON?.errors || {})[0]?.[0] ||
                            'Could not save these settings.';
                        showError('Not saved', errorMsg);
                    },
                    complete: function() {
                        button.prop('disabled', false).text(original);
                    }
                });
            });

            $('#two_factor_toggle_btn').on('change', function() {
                let isChecked = this.checked ? 1 : 0;
                $.ajax({
                    url: "{{ route('admin.settings.toggle2fa') }}",
                    method: "POST",
                    data: {
                        _token: "{{ csrf_token() }}",
                        enabled: isChecked
                    },
                    success: function(response) {
                        if (isChecked === 1) {
                            $('#live_qr_holder').html(response.qr_code);
                            $('#live_secret_input').val(response.secret_key);
                            $('#two_factor_live_block').slideDown(300);
                            showSuccess('Security Active!', response.message ||
                                'Two-Factor structural parameters locked.');
                        } else {
                            $('#two_factor_live_block').slideUp(300);
                            showSuccess('Security Disabled!', response.message ||
                                'Two-Factor auth bypass rule enabled.');
                        }
                    },
                    error: function() {
                        showError('Subsystem Error!',
                            'Internal cryptographic 2FA gateway cluster mapping timeout.');
                    }
                });
            });
        });
    </script>
@endpush
