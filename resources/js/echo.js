import Echo from 'laravel-echo';

import Pusher from 'pusher-js';
window.Pusher = Pusher;

/**
 * Create an Echo client authorized with the Sanctum API token.
 *
 * Private channels are authorized against /api/broadcasting/auth,
 * which is protected by the auth:sanctum middleware.
 *
 * @param {string} token Sanctum token returned by POST /api/auth/pin
 * @param {string} [apiUrl] Backend base URL, e.g. http://localhost:8000
 * @returns {Echo}
 */
export function createEcho(token, apiUrl = import.meta.env.VITE_APP_URL ?? '') {
    return new Echo({
        broadcaster: 'reverb',
        key: import.meta.env.VITE_REVERB_APP_KEY,
        wsHost: import.meta.env.VITE_REVERB_HOST,
        wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
        wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
        forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
        enabledTransports: ['ws', 'wss'],
        authEndpoint: `${apiUrl}/api/broadcasting/auth`,
        auth: {
            headers: {
                Authorization: `Bearer ${token}`,
                Accept: 'application/json',
            },
        },
    });
}

/**
 * Subscribe to statistics of closed shifts.
 *
 * Fired once per shift after it is closed (checked by the scheduler every 5 seconds).
 * The payload has the same shape as GET /api/shifts/current/x-report:
 * {kind, shift, createdAt, orders, openOrders, revenue, avgCheck, items, byPayType, ...}
 *
 * @param {Echo} echo
 * @param {(report: object) => void} callback
 * @returns {() => void} Unsubscribe function
 */
export function listenStatistics(echo, callback) {
    echo.private('statistics').listen('.statistics.updated', callback);

    return () => echo.leave('statistics');
}
