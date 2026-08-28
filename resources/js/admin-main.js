import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

/*
 * Read from the page, not from the build.
 *
 * These used to come from import.meta.env, which Vite inlines at build time. The
 * build is made on a developer machine and rsynced, so every environment shipped
 * with a developer's own 127.0.0.1 and each admin screen tried to open a websocket
 * to the viewer's own machine.
 *
 * When the server sends nothing, window.Echo is left undefined. Every listener in
 * the admin already checks for it, so a deployment without a broadcaster simply has
 * no live updates rather than a console full of failed connections.
 */
const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.content || '';

const reverbKey = meta('reverb-key');

if (reverbKey) {
    const scheme = meta('reverb-scheme') || 'https';
    const port = Number(meta('reverb-port')) || (scheme === 'https' ? 443 : 80);

    window.Echo = new Echo({
        broadcaster: 'reverb',
        key: reverbKey,
        wsHost: meta('reverb-host') || window.location.hostname,
        wsPort: port,
        wssPort: port,
        forceTLS: scheme === 'https',
        enabledTransports: ['ws', 'wss'],
    });
}

$(document).ready(function () {
    if (typeof window.Echo !== 'undefined') {
        window.Echo.channel('g2g-orders-channel')
            .listen('.g2g.order.event', (e) => {
                console.log("Apple Style Websocket Signal:", e.data);

                let appleIcon = '🎉';
                if (e.data.type === 'created') appleIcon = '📦';
                if (e.data.type === 'awaiting') appleIcon = '⏳';
                if (e.data.type === 'cancelled' || e.data.type === 'dispute') appleIcon = '🚨';
                if (e.data.type === 'refunded') appleIcon = '⚠️';

                let orderViewUrl = "/admin/g2g/orders/view/" + e.data.order_id;

                const AppleToast = Swal.mixin({
                    toast: true,
                    position: 'top',
                    showConfirmButton: false,
                    timer: 7000,
                    timerProgressBar: true,
                    customClass: {
                        container: 'apple-toast-container',
                        popup: 'apple-toast-popup',
                        title: 'apple-toast-title',
                        htmlContainer: 'apple-toast-html',
                        timerProgressBar: 'apple-toast-progressbar'
                    },
                    showClass: {
                        popup: 'animate__animated animate__fadeInDown animate__faster'
                    },
                    hideClass: {
                        popup: 'animate__animated animate__fadeOutUp animate__faster'
                    },
                    didOpen: (toast) => {
                        toast.addEventListener('mouseenter', Swal.stopTimer)
                        toast.addEventListener('mouseleave', Swal.resumeTimer)
                        toast.style.cursor = 'pointer';
                        toast.addEventListener('click', function (event) {
                            window.location.href = orderViewUrl;
                        });
                    }
                });

                AppleToast.fire({
                    title: `${appleIcon} &nbsp; ${e.data.title}`,
                    html: `<div>${e.data.message}</div>
                           <div style="font-size: 11px; color: #007aff; margin-top: 5px; font-weight: 500;">
                               Open Registry Details &rarr;
                           </div>`
                });

                if ($.fn.DataTable.isDataTable('#g2g-orders-table')) {
                    $('#g2g-orders-table').DataTable().ajax.reload(null, false);
                }

                let audio = new Audio('https://assets.mixkit.co/active_storage/sfx/2869/2869-500.wav');
                audio.play().catch(err => console.log('Audio playback blocked by browser security.', err));
            });
    }
});