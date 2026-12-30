<?php

namespace LiveNet\LiveNetAuth\Support;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Finds panel accounts whose LiveNet (Authentik) account no longer exists.
 *
 * Panel accounts are matched to Authentik by email. If someone's Authentik account is deleted but
 * their panel account stays, a stranger who later signs up with that email would be linked to the old
 * account and could reach its servers. An account counts as still existing only if Authentik has a user
 * whose ID is the one stored in the panel account's link (the "sub" from the sign-in). Matching by email
 * or username would count a stranger who reused the address as the original person. Uses a read-only
 * Authentik token, and never acts on an answer it could not fully read.
 */
class Orphans
{
    /**
     * @return array<int, array{user: User, owns: bool}>
     *
     * @throws RuntimeException when Authentik cannot give a clear answer (nothing should be changed then)
     */
    public static function scan(): array
    {
        $base = rtrim((string) config('livenet-auth.authentik_url'), '/');
        $token = (string) config('livenet-auth.authentik_api_token');
        $provider = (string) config('livenet-auth.provider');

        if ($base === '' || $token === '') {
            throw new RuntimeException('Set the Authentik address and API token first (Admin -> Plugins -> LiveNet Auth -> Settings).');
        }

        $ids = self::people($base, $token);

        $orphans = [];
        $matched = 0;
        $checked = 0;
        foreach (User::query()->get() as $user) {
            $links = is_array($user->oauth) ? $user->oauth : [];
            if (!isset($links[$provider]) || $user->isRootAdmin()) {
                continue;
            }

            $sub = $links[$provider];
            if (!is_string($sub) && !is_int($sub)) {
                continue; // a link in a shape we do not know: leave it alone rather than guess
            }
            $sub = mb_strtolower(trim((string) $sub));
            if ($sub === '') {
                continue;
            }

            $checked++;
            if (isset($ids[$sub])) {
                $matched++;

                continue;
            }

            // Pelican refuses to delete accounts that own servers, so those need a person to sort out.
            $orphans[] = ['user' => $user, 'owns' => $user->servers()->exists()];
        }

        // If not one linked account matches, the IDs are probably not in the form this compares (the provider's
        // "Subject mode" in Authentik may not be the default hashed user ID), and every account would look orphaned.
        if ($checked > 0 && $matched === 0) {
            throw new RuntimeException('No panel account matched an Authentik user by ID, so nothing was checked. Check that the provider\'s Subject mode in Authentik is "Based on the hashed User ID".');
        }

        return $orphans;
    }

    /**
     * Every ID Authentik has for a user (including deactivated accounts): the hashed user ID Authentik uses as the
     * "sub" by default, the user's UUID and its numeric ID, lower-cased and used as array keys for quick lookup.
     *
     * @return array<string, true>
     */
    private static function people(string $base, string $token): array
    {
        $ids = [];
        $page = 1;

        for ($guard = 0; $guard < 200; $guard++) {
            $response = Http::withToken($token)->acceptJson()->timeout(15)
                ->get($base . '/api/v3/core/users/', ['page' => $page, 'page_size' => 200, 'include_groups' => 'false']);

            if (!$response->successful()) {
                throw new RuntimeException('Authentik answered HTTP ' . $response->status() . '.');
            }

            $data = $response->json();
            if (!is_array($data) || !isset($data['results']) || !is_array($data['results'])) {
                throw new RuntimeException('Authentik\'s answer was not in the expected format.');
            }

            foreach ($data['results'] as $person) {
                foreach (['uid', 'uuid', 'pk'] as $field) {
                    if (isset($person[$field]) && (is_string($person[$field]) || is_int($person[$field])) && (string) $person[$field] !== '') {
                        $ids[mb_strtolower((string) $person[$field])] = true;
                    }
                }
            }

            $next = (int) ($data['pagination']['next'] ?? 0);
            if ($next <= 0) {
                if (!$ids) {
                    throw new RuntimeException('Authentik returned no users at all.');
                }

                return $ids;
            }

            $page = $next;
        }

        throw new RuntimeException('Too many pages from Authentik.');
    }
}
