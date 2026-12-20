<?php

declare(strict_types=1);

/**
 * NOTICE OF LICENSE.
 *
 * UNIT3D Community Edition is open-sourced software licensed under the GNU Affero General Public License v3.0
 * The details is bundled with this project in the file LICENSE.txt.
 *
 * @project    UNIT3D Community Edition
 *
 * @author     HDVinnie <hdinnovations@protonmail.com>
 * @license    https://www.gnu.org/licenses/agpl-3.0.en.html/ GNU Affero General Public License v3.0
 */

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;

class Authenticate extends Middleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  string[]  ...$guards
     * @return mixed
     */
    public function handle($request, Closure $next, ...$guards)
    {
        // For API requests, ensure they're treated as JSON to prevent redirects
        if ($request->is('api/*')) {
            $request->headers->set('Accept', 'application/json');
            
            // Extract Bearer token from Authorization header for API requests
            // The token guard looks for api_token in input or headers
            if ($request->bearerToken()) {
                $token = $request->bearerToken();
                // Merge into request input so token guard can find it
                $request->merge(['api_token' => $token]);
                // Also set as header as fallback
                $request->headers->set('api_token', $token);
            }
        }

        $this->authenticate($request, $guards);

        // Privileged API access is reserved for the existing customer integration
        // identity. Preserve its historical contribution namespace while strictly
        // limiting it to the operations the portal actually needs.
        if (in_array('api', $guards, true)) {
            $caller = $request->user();
            $group = $caller?->group;
            if ($caller && (in_array((int) $caller->id, [1, 2, 3], true)
                || $group?->is_owner || $group?->is_admin || $group?->is_modo)) {
                $allowed = [
                    'GET' => [
                        'api/user', 'api/torrents', 'api/torrents/filter', 'api/torrents/{id}',
                        'api/user/torrent-contributions/capabilities',
                        'api/user/torrent-contributions/{contributionId}',
                    ],
                    'POST' => [
                        'api/user', 'api/user/torrents', 'api/user/verify', 'api/user/verify-torrents',
                        'api/user/update-password', 'api/user/activate', 'api/user/auto-login-token',
                        'api/user/remove-all-torrents', 'api/user/restore', 'api/user/enable-downloads',
                    ],
                    'PUT' => ['api/user/torrent-contributions/{contributionId}'],
                ];

                if ((int) $caller->id !== 3
                    || !in_array($request->route()?->uri(), $allowed[$request->method()] ?? [], true)) {
                    return response()->json(['message' => 'This credential is not authorised for this operation.'], 403);
                }
            }
        }

        return $next($request);
    }

    /**
     * Get the path the user should be redirected to when they are not authenticated.
     */
    protected function redirectTo(Request $request): ?string
    {
        // For API requests, never redirect (return 401 JSON response instead)
        if ($request->is('api/*') || $request->expectsJson()) {
            return null;
        }

        return route('login');
    }
}
