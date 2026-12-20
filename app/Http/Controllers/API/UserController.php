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

namespace App\Http\Controllers\API;

use App\Http\Resources\UserResource;
use App\Mail\WelcomeNewUser;
use App\Models\Group;
use App\Models\Torrent;
use App\Models\User;
use App\Rules\EmailBlacklist;
use App\Services\TorrentContributionLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends BaseController
{
    final public function show(): UserResource
    {
        $user = auth()->user();

        UserResource::withoutWrapping();

        return new UserResource($user);
    }

    /**
     * Create a new user via API with automatic validation.
     *
     * @param Request $request
     *
     * @throws \Random\RandomException
     * @return \Illuminate\Http\JsonResponse
     */
    final public function store(Request $request): \Illuminate\Http\JsonResponse
    {
        // Check if an authenticated user has owner permissions
        if (!auth()->user()->group->is_owner) {
            return $this->sendError('Unauthorized', 'You do not have permission to create users', 403);
        }

        // Validate the request
        $request->validate([
            'customer_id' => 'required|integer|unique:users,customer_id',
            'email'       => [
                'required',
                'string',
                'email',
                'max:70',
                'unique:users',
                Rule::when(config('email-blacklist.enabled') === true, fn () => new EmailBlacklist()),
            ],
            'username'    => [
                'nullable',
                'string',
                'alpha_dash',
                'between:3,25',
                'unique:users',
            ],
        ]);

        // Use provided username or parse from email (everything before the @)
        $username = $request->username ?? Str::before($request->email, '@');

        // If username was derived from email, make sure it's unique, append digits if needed
        // If username was provided, validation already ensures uniqueness
        if (!$request->has('username')) {
            $originalUsername = $username;
            $counter = 1;

            while (User::where('username', $username)->exists()) {
                $username = $originalUsername.$counter;
                $counter++;
            }
        }

        // Generate a secure random password that meets the password requirements
        // At least 12 characters with mixed case, letters, numbers and not compromised
        $password = $this->generateSecurePassword();

        // Get the user group
        $memberGroup = cache()->rememberForever('member_group', fn () => Group::query()->where('slug', '=', 'user')->pluck('id'));

        // Create the user
        $user = User::create([
            'customer_id'       => $request->customer_id,
            'username'          => $username,
            'email'             => $request->email,
            'password'          => Hash::make($password),
            'passkey'           => md5(random_bytes(60).$username),
            'rsskey'            => md5(random_bytes(60).$username),
            'uploaded'          => config('other.default_upload'),
            'downloaded'        => config('other.default_download'),
            'can_download'      => 1,
            'group_id'          => $memberGroup[0],
            'active'            => true,
            'email_verified_at' => now(),
        ]);

        // Create associated records
        $user->passkeys()->create(['content' => $user->passkey]);
        $user->rsskeys()->create(['content' => $user->rsskey]);
        $user->emailUpdates()->create();

        // Send a welcome email with credentials
        Mail::to($user->email)->send(new WelcomeNewUser($user->username, $password));

        // IMPORTANT: Return the PLAIN TEXT password, not the hashed version
        return $this->sendResponse([
            'id'          => $user->id,
            'customer_id' => $request->customer_id,
            'username'    => $user->username,
            'email'       => $user->email,
            'password'    => $password,  // Plain text password for customer portal
        ], 'User created successfully');
    }

    /**
     * Verify a user exists and get their account details.
     * Used by customer portal to verify account creation and status.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    final public function verify(Request $request): \Illuminate\Http\JsonResponse
    {
        // Check if an authenticated user has owner permissions
        if (!auth()->user()->group->is_owner) {
            return $this->sendError('Unauthorized', 'You do not have permission to verify users', 403);
        }

        // Validate the request - require at least one identifier
        $request->validate([
            'customer_id'     => 'nullable|integer',
            'username'        => 'nullable|string',
            'email'           => 'nullable|string|email',
            'include_deleted' => 'nullable|boolean',
        ]);

        // Ensure at least one identifier is provided
        if (!$request->customer_id && !$request->username && !$request->email) {
            return $this->sendError(
                'Validation Error',
                'You must provide at least one of: customer_id, username, or email',
                422
            );
        }

        // Build query based on provided identifiers
        // Use case-insensitive matching for email to handle variations
        // Optionally include soft-deleted users
        $query = $request->boolean('include_deleted') ? User::withTrashed() : User::query();
        
        if ($request->customer_id) {
            $query->orWhere('customer_id', $request->customer_id);
        }
        if ($request->username) {
            $query->orWhere('username', $request->username);
        }
        if ($request->email) {
            // Case-insensitive email lookup using LOWER()
            $query->orWhereRaw('LOWER(email) = ?', [strtolower($request->email)]);
        }

        $user = $query->first();

        if (!$user) {
            return $this->sendResponse([
                'exists'    => false,
                'searched'  => [
                    'customer_id' => $request->customer_id,
                    'username'    => $request->username,
                    'email'       => $request->email,
                ],
            ], 'User not found');
        }

        if ($this->protectedCustomerTarget($user, true)) {
            return $this->sendError('Unauthorized', 'This account requires direct staff review', 403);
        }

        // Get attached torrents count
        $attachedTorrentCount = $user->attachedTorrents()->count();
        $attachedTorrentIds = $user->attachedTorrents()->pluck('torrents.id')->toArray();

        return $this->sendResponse([
            'exists'              => true,
            'user_id'             => $user->id,
            'customer_id'         => $user->customer_id,
            'username'            => $user->username,
            'email'               => $user->email,
            'active'              => (bool) $user->active,
            'can_download'        => (bool) $user->can_download,
            'group_id'            => $user->group_id,
            'group_name'          => $user->group?->name,
            'is_deleted'          => $user->trashed(),
            'deleted_at'          => $user->deleted_at?->toIso8601String(),
            'created_at'          => $user->created_at?->toIso8601String(),
            'last_login'          => $user->last_login?->toIso8601String(),
            'attached_torrents'   => $attachedTorrentIds,
            'attached_torrent_count' => $attachedTorrentCount,
        ], 'User found');
    }

    /**
     * Verify torrent access for a user.
     * Returns which torrents the user has access to.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    final public function verifyTorrents(Request $request): \Illuminate\Http\JsonResponse
    {
        // Check if an authenticated user has owner permissions
        if (!auth()->user()->group->is_owner) {
            return $this->sendError('Unauthorized', 'You do not have permission to verify torrent access', 403);
        }

        // Validate the request
        $request->validate([
            'customer_id' => 'nullable|integer',
            'username'    => 'nullable|string',
            'email'       => 'nullable|string|email',
            'torrent_ids' => 'nullable|array',
            'torrent_ids.*' => 'integer',
        ]);

        // Ensure at least one identifier is provided
        if (!$request->customer_id && !$request->username && !$request->email) {
            return $this->sendError(
                'Validation Error',
                'You must provide at least one of: customer_id, username, or email',
                422
            );
        }

        // Find the user (case-insensitive email lookup)
        $query = User::query();
        
        if ($request->customer_id) {
            $query->orWhere('customer_id', $request->customer_id);
        }
        if ($request->username) {
            $query->orWhere('username', $request->username);
        }
        if ($request->email) {
            $query->orWhereRaw('LOWER(email) = ?', [strtolower($request->email)]);
        }

        $user = $query->first();

        if (!$user) {
            return $this->sendResponse([
                'exists'    => false,
                'verified'  => false,
                'searched'  => [
                    'customer_id' => $request->customer_id,
                    'username'    => $request->username,
                    'email'       => $request->email,
                ],
            ], 'User not found');
        }

        if ($this->protectedCustomerTarget($user, true)) {
            return $this->sendError('Unauthorized', 'This account requires direct staff review', 403);
        }

        // Get all attached torrents for the user
        $attachedTorrents = $user->attachedTorrents()
            ->select('torrents.id', 'torrents.name', 'torrents.created_at')
            ->get();

        $attachedTorrentIds = $attachedTorrents->pluck('id')->toArray();

        // If specific torrent IDs were requested, check which ones the user has
        $requestedTorrents = $request->torrent_ids ?? [];
        $verificationResults = [];
        
        if (!empty($requestedTorrents)) {
            foreach ($requestedTorrents as $torrentId) {
                $verificationResults[$torrentId] = [
                    'has_access' => in_array($torrentId, $attachedTorrentIds),
                ];
            }
        }

        return $this->sendResponse([
            'exists'              => true,
            'verified'            => true,
            'user_id'             => $user->id,
            'customer_id'         => $user->customer_id,
            'username'            => $user->username,
            'email'               => $user->email,
            'active'              => (bool) $user->active,
            'can_download'        => (bool) $user->can_download,
            'attached_torrents'   => $attachedTorrents->toArray(),
            'attached_torrent_ids' => $attachedTorrentIds,
            'attached_torrent_count' => count($attachedTorrentIds),
            'verification_results' => $verificationResults,
            'all_requested_have_access' => empty($requestedTorrents) || empty(array_diff($requestedTorrents, $attachedTorrentIds)),
        ], 'Torrent access verified');
    }

    /**
     * Update a user's password.
     * Can accept a new password or generate a random one.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    final public function updatePassword(Request $request): \Illuminate\Http\JsonResponse
    {
        // Check if an authenticated user has owner permissions
        if (!auth()->user()->group->is_owner) {
            return $this->sendError('Unauthorized', 'You do not have permission to update user passwords', 403);
        }

        // Validate the request
        $request->validate([
            'customer_id' => 'nullable|integer',
            'username'    => 'nullable|string',
            'email'       => 'nullable|string|email',
            'password'    => 'nullable|string|min:8|max:128',
            'generate'    => 'nullable|boolean',
        ]);

        // Ensure at least one identifier is provided
        if (!$request->customer_id && !$request->username && !$request->email) {
            return $this->sendError(
                'Validation Error',
                'You must provide at least one of: customer_id, username, or email',
                422
            );
        }

        // Find the user (case-insensitive email lookup)
        $query = User::query();
        
        if ($request->customer_id) {
            $query->orWhere('customer_id', $request->customer_id);
        }
        if ($request->username) {
            $query->orWhere('username', $request->username);
        }
        if ($request->email) {
            $query->orWhereRaw('LOWER(email) = ?', [strtolower($request->email)]);
        }

        $user = $query->first();

        if (!$user) {
            return $this->sendError('User Not Found', 'Unable to find user with the provided identifier', 404);
        }

        if ($this->protectedCustomerTarget($user)) {
            return $this->sendError('Unauthorized', 'This account requires direct staff review', 403);
        }

        // Determine the new password
        $newPassword = null;
        $passwordGenerated = false;

        if ($request->has('password') && !empty($request->password)) {
            // Use provided password
            $newPassword = $request->password;
        } elseif ($request->boolean('generate', true)) {
            // Generate a new password
            $newPassword = $this->generateSecurePassword();
            $passwordGenerated = true;
        } else {
            return $this->sendError(
                'Validation Error',
                'You must provide a password or set generate=true',
                422
            );
        }

        // Update the user's password
        $user->password = Hash::make($newPassword);
        $user->save();

        return $this->sendResponse([
            'success'           => true,
            'user_id'           => $user->id,
            'customer_id'       => $user->customer_id,
            'username'          => $user->username,
            'email'             => $user->email,
            'password'          => $newPassword,
            'password_generated' => $passwordGenerated,
            'updated_at'        => $user->updated_at?->toIso8601String(),
        ], 'Password updated successfully');
    }

    /**
     * Activate a user account.
     * Moves user from validating group to active member group and sets active=true.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    final public function activate(Request $request): \Illuminate\Http\JsonResponse
    {
        // Check if an authenticated user has owner permissions
        if (!auth()->user()->group->is_owner) {
            return $this->sendError('Unauthorized', 'You do not have permission to activate users', 403);
        }

        // Validate the request
        $request->validate([
            'customer_id' => 'nullable|integer',
            'username'    => 'nullable|string',
            'email'       => 'nullable|string|email',
        ]);

        // Ensure at least one identifier is provided
        if (!$request->customer_id && !$request->username && !$request->email) {
            return $this->sendError(
                'Validation Error',
                'You must provide at least one of: customer_id, username, or email',
                422
            );
        }

        // Find the user
        $query = User::query();
        
        if ($request->customer_id) {
            $query->orWhere('customer_id', $request->customer_id);
        }
        if ($request->username) {
            $query->orWhere('username', $request->username);
        }
        if ($request->email) {
            $query->orWhereRaw('LOWER(email) = ?', [strtolower($request->email)]);
        }

        $user = $query->first();

        if (!$user) {
            return $this->sendError('User Not Found', 'Unable to find user with the provided identifier', 404);
        }

        if ($this->protectedCustomerTarget($user)) {
            return $this->sendError('Unauthorized', 'This account requires direct staff review', 403);
        }

        // Get the member group (active users group)
        $memberGroup = cache()->rememberForever('member_group', fn () => Group::query()->where('slug', '=', 'user')->first());

        if (!$memberGroup) {
            return $this->sendError('Configuration Error', 'Member group not found', 500);
        }

        // Update the user - activate them and move to member group
        $previousGroupId = $user->group_id;
        $user->active = true;
        $user->can_download = true;  // Ensure download capability is enabled
        $user->email_verified_at = $user->email_verified_at ?? now();
        if (in_array($user->group->slug, ['validating', 'pruned'], true)) {
            $user->group_id = $memberGroup->id;
        }
        $user->save();

        return $this->sendResponse([
            'success'           => true,
            'user_id'           => $user->id,
            'customer_id'       => $user->customer_id,
            'username'          => $user->username,
            'email'             => $user->email,
            'active'            => (bool) $user->active,
            'group_id'          => $user->group_id,
            'group_name'        => $user->group_id === $memberGroup->id ? $memberGroup->name : $user->group?->name,
            'previous_group_id' => $previousGroupId,
            'updated_at'        => $user->updated_at?->toIso8601String(),
        ], 'User activated successfully');
    }

    /**
     * Attach torrents to a user by customer_id, username, or email.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    final public function attachTorrents(Request $request): \Illuminate\Http\JsonResponse
    {
        // Check if an authenticated user has owner permissions
        if (!auth()->user()->group->is_owner) {
            return $this->sendError('Unauthorized', 'You do not have permission to attach torrents to users', 403);
        }

        // Validate the request - require exactly one identifier
        $request->validate([
            'customer_id' => 'nullable|integer|exists:users,customer_id',
            'username'    => 'nullable|string|exists:users,username',
            'email'       => 'nullable|string|email|exists:users,email',
            'torrent_sku' => 'required|array|min:1|max:1000',
            'torrent_sku.*' => 'integer|exists:torrents,id',
        ], [
            'customer_id.exists' => 'No user found with the provided customer_id.',
            'username.exists'    => 'No user found with the provided username.',
            'email.exists'      => 'No user found with the provided email.',
        ]);

        // Ensure exactly one identifier is provided
        $identifiers = array_filter([
            'customer_id' => $request->customer_id,
            'username'    => $request->username,
            'email'       => $request->email,
        ]);

        if (count($identifiers) !== 1) {
            return $this->sendError(
                'Validation Error',
                'You must provide exactly one of: customer_id, username, or email',
                422
            );
        }

        // Find the user by the provided identifier
        $user = null;
        if ($request->has('customer_id') && $request->customer_id !== null) {
            $user = User::where('customer_id', $request->customer_id)->firstOrFail();
        } elseif ($request->has('username') && $request->username !== null) {
            $user = User::where('username', $request->username)->firstOrFail();
        } elseif ($request->has('email') && $request->email !== null) {
            $user = User::whereRaw('LOWER(email) = ?', [strtolower($request->email)])->firstOrFail();
        }

        if (!$user) {
            return $this->sendError('User Not Found', 'Unable to find user with the provided identifier', 404);
        }

        if ($this->protectedCustomerTarget($user)) {
            return $this->sendError('Unauthorized', 'This account requires direct staff review', 403);
        }

        // Since validation already ensures all torrent IDs exist, use them directly
        // Ensure they're integers for consistency
        $torrentIds = array_map('intval', $request->torrent_sku);
        
        // Record explicit independent support even when a purchase already
        // supplies the same effective attachment.
        try {
            $receipt = (new TorrentContributionLedger(DB::connection()->getPdo()))->attachIndependent((int) $user->id, $torrentIds);
        } catch (\Throwable) {
            return $this->sendError('Torrent Access Unavailable', 'Current torrent access could not be changed. Please try again.', 503);
        }
        $previousCount = $receipt['previous_count'];
        $attachedTorrents = $receipt['attached_torrents'];
        $newCount = count($attachedTorrents);

        // Verify which of the requested torrents are now attached
        $verificationResults = [];
        foreach ($torrentIds as $torrentId) {
            $verificationResults[$torrentId] = [
                'requested'   => true,
                'has_access'  => in_array($torrentId, $attachedTorrents),
            ];
        }

        return $this->sendResponse([
            'customer_id'           => $user->customer_id,
            'user_id'               => $user->id,
            'username'              => $user->username,
            'email'                 => $user->email,
            'attached_torrents'     => $attachedTorrents,
            'attached_torrent_count' => $newCount,
            'previous_count'        => $previousCount,
            'newly_attached'        => $receipt['newly_attached'],
            'newly_attached_count'  => $newCount - $previousCount,
            'verification_results'  => $verificationResults,
            'all_verified'          => !in_array(false, array_column($verificationResults, 'has_access')),
        ], 'Torrents attached successfully');
    }

    /**
     * Generate an auto-login token for a user.
     * The token can be used once to log in the user automatically.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    final public function generateAutoLoginToken(Request $request): \Illuminate\Http\JsonResponse
    {
        // Check if an authenticated user has owner permissions
        if (!auth()->user()->group->is_owner) {
            return $this->sendError('Unauthorized', 'You do not have permission to generate auto-login tokens', 403);
        }

        // Validate the request
        $request->validate([
            'customer_id'        => 'nullable|integer',
            'username'           => 'nullable|string',
            'email'              => 'nullable|string|email',
            'expires_in_minutes' => 'nullable|integer|min:1|max:60',
        ]);

        // Ensure at least one identifier is provided
        if (!$request->customer_id && !$request->username && !$request->email) {
            return $this->sendError(
                'Validation Error',
                'You must provide at least one of: customer_id, username, or email',
                422
            );
        }

        // Find the user (case-insensitive email lookup)
        $query = User::query();
        
        if ($request->customer_id) {
            $query->orWhere('customer_id', $request->customer_id);
        }
        if ($request->username) {
            $query->orWhere('username', $request->username);
        }
        if ($request->email) {
            $query->orWhereRaw('LOWER(email) = ?', [strtolower($request->email)]);
        }

        $user = $query->first();

        if (!$user) {
            return $this->sendError('User Not Found', 'Unable to find user with the provided identifier', 404);
        }

        // Check if user is active
        if (!$user->active) {
            return $this->sendError('User Inactive', 'User account is not active', 403);
        }

        // Staff and reserved service identities must authenticate directly.
        if ($this->protectedCustomerTarget($user)) {
            return $this->sendError('Unauthorized', 'This account must sign in directly', 403);
        }

        // Use the AutoLoginToken model to generate token (stored in database)
        $expiresInMinutes = $request->integer('expires_in_minutes', 5);
        $autoLoginToken = \App\Models\AutoLoginToken::generateFor($user, $expiresInMinutes);

        // Build the auto-login URL (uses path format: /auto-login/{token})
        $autoLoginUrl = url('/auto-login/' . $autoLoginToken->token);

        return $this->sendResponse([
            'success'            => true,
            'user_id'            => $user->id,
            'username'           => $user->username,
            'token'              => $autoLoginToken->token,
            'auto_login_url'     => $autoLoginUrl,
            'expires_at'         => $autoLoginToken->expires_at->toIso8601String(),
            'expires_in_minutes' => $expiresInMinutes,
        ], 'Auto-login token generated successfully');
    }

    /**
     * Remove all torrents from a user.
     * Used when unlinking a RetroHo account from the customer portal.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    final public function removeAllTorrents(Request $request): \Illuminate\Http\JsonResponse
    {
        // Check if an authenticated user has owner permissions
        if (!auth()->user()->group->is_owner) {
            return $this->sendError('Unauthorized', 'You do not have permission to remove torrents from users', 403);
        }

        // Validate the request
        $request->validate([
            'customer_id' => 'nullable|integer',
            'username'    => 'nullable|string',
            'email'       => 'nullable|string|email',
            'reason'      => 'nullable|string|max:255',
        ]);

        // Ensure at least one identifier is provided
        if (!$request->customer_id && !$request->username && !$request->email) {
            return $this->sendError(
                'Validation Error',
                'You must provide at least one of: customer_id, username, or email',
                422
            );
        }

        // Find the user
        $query = User::query();
        
        if ($request->customer_id) {
            $query->orWhere('customer_id', $request->customer_id);
        }
        if ($request->username) {
            $query->orWhere('username', $request->username);
        }
        if ($request->email) {
            $query->orWhereRaw('LOWER(email) = ?', [strtolower($request->email)]);
        }

        $user = $query->first();

        if (!$user) {
            return $this->sendError('User Not Found', 'Unable to find user with the provided identifier', 404);
        }

        if ($this->protectedCustomerTarget($user, true)) {
            return $this->sendError('Unauthorized', 'This account requires direct staff review', 403);
        }

        // Withdraw independent support under the same lock as source changes.
        // The receipt names only attachments actually removed in that transaction.
        try {
            $receipt = (new TorrentContributionLedger(DB::connection()->getPdo()))->removeIndependent((int) $user->id);
        } catch (\Throwable) {
            return $this->sendError('Torrent Access Unavailable', 'Current torrent access could not be changed. Please try again.', 503);
        }

        return $this->sendResponse([
            'success'          => true,
            'user_id'          => $user->id,
            'customer_id'      => $user->customer_id,
            'username'         => $user->username,
            'email'            => $user->email,
            'torrents_removed' => $receipt['removed_count'],
            'removed_count'    => $receipt['removed_count'],
            'torrent_ids'      => $receipt['removed_torrent_ids'],
            'retained_source_count' => $receipt['retained_source_count'],
            'source_contributions_preserved' => true,
            'reason'           => $request->reason ?? 'Account unlinked from portal',
        ], 'Independent torrent attachments removed; active source contributions are preserved');
    }

    /**
     * Restore a soft-deleted user account.
     * Also resets their password and returns the new credentials.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    final public function restore(Request $request): \Illuminate\Http\JsonResponse
    {
        // Check if an authenticated user has owner permissions
        if (!auth()->user()->group->is_owner) {
            return $this->sendError('Unauthorized', 'You do not have permission to restore users', 403);
        }

        // Validate the request
        $request->validate([
            'customer_id' => 'nullable|integer',
            'username'    => 'nullable|string',
            'email'       => 'nullable|string|email',
        ]);

        // Ensure at least one identifier is provided
        if (!$request->customer_id && !$request->username && !$request->email) {
            return $this->sendError(
                'Validation Error',
                'You must provide at least one of: customer_id, username, or email',
                422
            );
        }

        // Find the user INCLUDING soft-deleted ones
        $query = User::withTrashed();
        
        if ($request->customer_id) {
            $query->orWhere('customer_id', $request->customer_id);
        }
        if ($request->username) {
            $query->orWhere('username', $request->username);
        }
        if ($request->email) {
            $query->orWhereRaw('LOWER(email) = ?', [strtolower($request->email)]);
        }

        $user = $query->first();

        if (!$user) {
            return $this->sendError('User Not Found', 'Unable to find user with the provided identifier', 404);
        }

        if ($this->protectedCustomerTarget($user)) {
            return $this->sendError('Unauthorized', 'This account requires direct staff review', 403);
        }

        // Check if user is actually deleted
        if (!$user->trashed()) {
            return $this->sendResponse([
                'restored'    => false,
                'was_deleted' => false,
                'user_id'     => $user->id,
                'username'    => $user->username,
                'email'       => $user->email,
                'message'     => 'User is not deleted, no restoration needed',
            ], 'User is already active');
        }

        // Restore the user
        $user->restore();

        // Get the member group
        $memberGroup = cache()->rememberForever('member_group', fn () => Group::query()->where('slug', '=', 'user')->first());

        // Generate a new password and fully reactivate the account
        $newPassword = $this->generateSecurePassword();
        $user->password = Hash::make($newPassword);
        $user->active = true;
        $user->can_download = true;  // IMPORTANT: Re-enable download capability
        $user->group_id = $memberGroup->id;  // Move back to User group
        $user->save();

        return $this->sendResponse([
            'restored'    => true,
            'user_id'     => $user->id,
            'customer_id' => $user->customer_id,
            'username'    => $user->username,
            'email'       => $user->email,
            'password'    => $newPassword,
            'active'      => (bool) $user->active,
            'group_id'    => $user->group_id,
            'group_name'  => $memberGroup->name,
            'restored_at' => now()->toIso8601String(),
        ], 'User restored successfully');
    }

    /**
     * Enable download capability for a user.
     * Fixes users who have can_download = false but should be able to download.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    final public function enableDownloads(Request $request): \Illuminate\Http\JsonResponse
    {
        // Check if an authenticated user has owner permissions
        if (!auth()->user()->group->is_owner) {
            return $this->sendError('Unauthorized', 'You do not have permission to enable downloads for users', 403);
        }

        // Validate the request
        $request->validate([
            'customer_id' => 'nullable|integer',
            'username'    => 'nullable|string',
            'email'       => 'nullable|string|email',
        ]);

        // Ensure at least one identifier is provided
        if (!$request->customer_id && !$request->username && !$request->email) {
            return $this->sendError(
                'Validation Error',
                'You must provide at least one of: customer_id, username, or email',
                422
            );
        }

        // Find the user (case-insensitive email lookup)
        $query = User::query();
        
        if ($request->customer_id) {
            $query->orWhere('customer_id', $request->customer_id);
        }
        if ($request->username) {
            $query->orWhere('username', $request->username);
        }
        if ($request->email) {
            $query->orWhereRaw('LOWER(email) = ?', [strtolower($request->email)]);
        }

        $user = $query->first();

        if (!$user) {
            return $this->sendError('User Not Found', 'Unable to find user with the provided identifier', 404);
        }

        if ($this->protectedCustomerTarget($user)) {
            return $this->sendError('Unauthorized', 'This account requires direct staff review', 403);
        }

        // Check previous state
        $wasDisabled = !$user->can_download;
        $previousGroupId = $user->group_id;
        $groupChanged = false;

        // Get the member group and pruned group
        $memberGroup = cache()->rememberForever('member_group', fn () => Group::query()->where('slug', '=', 'user')->first());
        $prunedGroup = Group::query()->where('slug', '=', 'pruned')->first();

        // Enable downloads
        $user->can_download = true;
        $user->active = true;  // Also ensure they're active
        
        // If user is in Pruned group, move them back to User group
        if ($prunedGroup && $user->group_id === $prunedGroup->id) {
            $user->group_id = $memberGroup->id;
            $groupChanged = true;
        }
        
        $user->save();

        return $this->sendResponse([
            'success'            => true,
            'user_id'            => $user->id,
            'customer_id'        => $user->customer_id,
            'username'           => $user->username,
            'email'              => $user->email,
            'can_download'       => (bool) $user->can_download,
            'active'             => (bool) $user->active,
            'was_disabled'       => $wasDisabled,
            'group_changed'      => $groupChanged,
            'previous_group_id'  => $previousGroupId,
            'group_id'           => $user->group_id,
            'group_name'         => $user->group?->name,
            'updated_at'         => $user->updated_at?->toIso8601String(),
        ], $wasDisabled ? 'Downloads enabled successfully' : 'User already had downloads enabled');
    }

    /**
     * Generate a secure password that meets the requirements:
     * - Minimum 12 characters
     * - Contains mixed case letters
     * - Contains numbers
     * - Not compromised (handled by Laravel's uncompromised validation)
     *
     * @throws \Random\RandomException
     * @return string
     */
    private function protectedCustomerTarget(User $user, bool $allowBlockedCustomer = false): bool
    {
        $group = $user->group;
        return !$group || $group->is_owner || $group->is_admin || $group->is_modo
            || in_array((int) $user->id, [1, 2, 3], true)
            || (!$allowBlockedCustomer && in_array($group->slug, ['banned', 'disabled'], true));
    }

    private function generateSecurePassword(): string
    {
        // Define character sets
        $lowercase = 'abcdefghijklmnopqrstuvwxyz';
        $uppercase = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $numbers = '0123456789';
        $specialChars = '!@#$%^&*()-_=+[]{}|;:,.<>?';

        // Start with at least one of each required character type
        $password =
            $lowercase[random_int(0, \strlen($lowercase) - 1)].
            $lowercase[random_int(0, \strlen($lowercase) - 1)].
            $uppercase[random_int(0, \strlen($uppercase) - 1)].
            $uppercase[random_int(0, \strlen($uppercase) - 1)].
            $numbers[random_int(0, \strlen($numbers) - 1)].
            $numbers[random_int(0, \strlen($numbers) - 1)].
            $specialChars[random_int(0, \strlen($specialChars) - 1)].
            $specialChars[random_int(0, \strlen($specialChars) - 1)];

        // Add more random characters to reach the minimum length
        $allChars = $lowercase.$uppercase.$numbers.$specialChars;
        $remainingLength = 16 - \strlen($password); // Using 16 chars for extra security

        for ($i = 0; $i < $remainingLength; $i++) {
            $password .= $allChars[random_int(0, \strlen($allChars) - 1)];
        }

        // Shuffle all characters to make the password unpredictable
        return str_shuffle($password);
    }
}
