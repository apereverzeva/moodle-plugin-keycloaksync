<?php
// This file is part of Moodle - http://moodle.org/

namespace local_keycloaksync;

defined('MOODLE_INTERNAL') || die();

class keycloak_client {
    private string $baseurl;
    private string $realm;
    private string $clientid;
    private string $clientsecret;
    private int $pagesize;
    private int $requesttimeout;
    private bool $enabledonly;
    private ?string $token = null;
    /** @var callable|null */
    private $logger = null;
    private ?int $maxusers = null;
    private ?int $createdfromms = null;
    private ?int $createdtoms = null;
    private bool $complete = false;

    public function __construct(
        ?callable $logger = null,
        ?int $requesttimeout = null,
        ?int $maxusers = null,
        ?int $createdfromms = null,
        ?int $createdtoms = null
    ) {
        $this->baseurl = rtrim((string)get_config('local_keycloaksync', 'keycloakbaseurl'), '/');
        $this->realm = (string)get_config('local_keycloaksync', 'realm');
        $this->clientid = (string)get_config('local_keycloaksync', 'clientid');
        $this->clientsecret = (string)get_config('local_keycloaksync', 'clientsecret');
        $pagesize = (int)get_config('local_keycloaksync', 'pagesize');
        $configuredtimeout = (int)get_config('local_keycloaksync', 'requesttimeout');
        $enabledonly = get_config('local_keycloaksync', 'enabledonly');
        $this->pagesize = $pagesize > 0 ? $pagesize : 100;
        $this->requesttimeout = $requesttimeout && $requesttimeout > 0
            ? $requesttimeout
            : ($configuredtimeout > 0 ? $configuredtimeout : 300);
        $this->enabledonly = $enabledonly === false ? true : (bool)$enabledonly;
        $this->logger = $logger;
        $this->maxusers = $maxusers && $maxusers > 0 ? $maxusers : null;
        $this->createdfromms = $createdfromms;
        $this->createdtoms = $createdtoms;
    }

    /**
     * @return \Generator<int, array<string, string>>
     */
    public function user_rows(): \Generator {
        $this->validate_config();
        $this->complete = false;

        $line = 1;
        $first = 0;
        $page = 0;
        $yielded = 0;
        $seenids = [];

        $createdfilter = '';
        if ($this->createdfromms !== null || $this->createdtoms !== null) {
            $createdfilter = ', createdFromMs=' . ($this->createdfromms ?? 'none') .
                ', createdToMs=' . ($this->createdtoms ?? 'none');
        }
        $this->log("Keycloak sync source: baseurl={$this->baseurl}, realm={$this->realm}, pagesize={$this->pagesize}, timeout={$this->requesttimeout}s{$createdfilter}");

        while (true) {
            $this->log("Reading users page: first={$first}, max={$this->pagesize}");
            $query = [
                'first' => $first,
                'max' => $this->pagesize,
            ];
            if ($this->createdfromms !== null && get_config('local_keycloaksync', 'servercreatedfilter')) {
                $query['createdAfter'] = $this->createdfromms;
            }
            $users = $this->request_json('GET', $this->admin_url('/users'), $query);
            $this->validate_list($users, 'users', true);

            if (!is_array($users) || count($users) === 0) {
                $this->log('No more users returned by Keycloak.');
                break;
            }
            $this->log('Users returned on page: ' . count($users));

            foreach ($users as $user) {
                if (isset($seenids[$user['id']])) {
                    if ($seenids[$user['id']] === $page) {
                        $this->log('Duplicate user entry in one Keycloak page: id=' . (string)$user['id'] .
                            ', username=' . (string)($user['username'] ?? '') . '; ignoring the duplicate copy.');
                        continue;
                    }
                    throw new \Exception('Repeated user ' . (string)$user['id'] .
                        ' across Keycloak pages; refusing to mark scan complete.');
                }
                $seenids[$user['id']] = $page;
                if (!is_array($user)) {
                    continue;
                }

                if ($this->enabledonly && array_key_exists('enabled', $user) && !$user['enabled']) {
                    $this->log('Skipping disabled user: ' . (string)($user['username'] ?? $user['id'] ?? ''));
                    continue;
                }

                if (!isset($user['createdTimestamp']) || !ctype_digit((string)$user['createdTimestamp']) ||
                        (int)$user['createdTimestamp'] < 1000) {
                    throw new \Exception('Missing or invalid Keycloak createdTimestamp; creation date cannot be inferred.');
                }
                if (!$this->matches_created_filter($user)) {
                    $this->log('Skipping user outside created filter: username=' . (string)($user['username'] ?? '') .
                        ', createdTimestamp=' . (string)($user['createdTimestamp'] ?? ''));
                    continue;
                }

                $userid = (string)($user['id'] ?? '');
                if ($userid === '') {
                    continue;
                }

                $groups = $this->user_groups($userid);
                $line++;
                $yielded++;
                $this->log('Prepared user row #' . $yielded . ': username=' . (string)($user['username'] ?? '') .
                    ', email=' . (string)($user['email'] ?? '') . ', groups=' . implode(',', $groups));

                yield $line => [
                    'user_id' => $userid,
                    'username' => (string)($user['username'] ?? ''),
                    'email' => (string)($user['email'] ?? ''),
                    'firstname' => (string)($user['firstName'] ?? ''),
                    'lastname' => (string)($user['lastName'] ?? ''),
                    'createdTimestamp' => (string)($user['createdTimestamp'] ?? ''),
                    'groups' => implode(',', $groups),
                ];

                if ($this->maxusers !== null && $yielded >= $this->maxusers) {
                    $this->log("Reached --max-users={$this->maxusers}, stopping Keycloak read.");
                    return;
                }
            }

            if (count($users) < $this->pagesize) {
                break;
            }
            $page++;
            $first += $this->pagesize;
        }
        $this->complete = true;
    }

    public function is_complete(): bool {
        return $this->complete;
    }

    /**
     * @return string[]
     */
    private function user_groups(string $userid): array {
        $names = [];
        $seen = [];
        for ($first = 0; ; $first += 100) {
            $groups = $this->request_json('GET', $this->admin_url('/users/' . rawurlencode($userid) . '/groups'),
                ['first' => $first, 'max' => 100]);
            $this->validate_list($groups, 'groups', false);
            $newids = 0;
            foreach ($groups as $group) {
                $id = (string)$group['id'];
                if (isset($seen[$id])) {
                    // Keycloak may duplicate membership rows (same id twice); the group set stays complete.
                    $this->log("Duplicate group entry for user {$userid}: group={$id}, name=" .
                        (string)($group['name'] ?? '') . ", first={$first}; ignoring the duplicate copy.");
                    continue;
                }
                $seen[$id] = true;
                $names[] = (string)$group['name'];
                $newids++;
            }
            if (count($groups) < 100) {
                break;
            }
            if ($newids === 0) {
                throw new \Exception("Repeated Keycloak groups page for user {$userid} at first={$first}; " .
                    'the paging offset was ignored and membership data would be incomplete.');
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * Total realm user count, or null when the endpoint fails (the gate is then skipped).
     */
    public function users_count(): ?int {
        try {
            $value = $this->request_json('GET', $this->admin_url('/users/count'), [], [], true, true, false);
        } catch (\Exception $e) {
            $this->log('users/count failed; count gate disabled for this run: ' . $e->getMessage());
            return null;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int)$value;
        }
        $this->log('users/count returned an unexpected value; count gate disabled for this run.');
        return null;
    }

    /**
     * Whether a user with exactly this username exists. Null means the lookup itself failed
     * and the caller must not treat the user as absent.
     */
    public function user_exists(string $username): ?bool {
        if ($username === '') {
            return false;
        }
        try {
            $users = $this->request_json('GET', $this->admin_url('/users'),
                ['username' => $username, 'exact' => 'true', 'max' => 1]);
        } catch (\Exception $e) {
            $this->log("User lookup failed for {$username}; assuming it may still exist: " . $e->getMessage());
            return null;
        }
        return is_array($users) && count($users) > 0;
    }

    private function validate_list($rows, string $kind, bool $users): void {
        if (!is_array($rows) || ($rows !== [] && array_keys($rows) !== range(0, count($rows) - 1))) {
            throw new \Exception("Keycloak {$kind} response is not a JSON list.");
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || $row['id'] === '' ||
                    (!$users && (!is_string($row['name'] ?? null) || $row['name'] === ''))) {
                throw new \Exception("Malformed Keycloak {$kind} entry; refusing to sync.");
            }
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private function matches_created_filter(array $user): bool {
        if ($this->createdfromms === null && $this->createdtoms === null) {
            return true;
        }

        $created = isset($user['createdTimestamp']) ? (int)$user['createdTimestamp'] : 0;
        if ($created <= 0) {
            return false;
        }
        if ($this->createdfromms !== null && $created < $this->createdfromms) {
            return false;
        }
        if ($this->createdtoms !== null && $created >= $this->createdtoms) {
            return false;
        }
        return true;
    }

    private function validate_config(): void {
        if (!function_exists('curl_init')) {
            throw new \Exception('PHP cURL extension is required for Keycloak API sync.');
        }

        foreach (['baseurl', 'realm', 'clientid', 'clientsecret'] as $property) {
            if ($this->{$property} === '') {
                throw new \Exception("Missing Keycloak setting: {$property}");
            }
        }
    }

    private function token(): string {
        if ($this->token !== null) {
            return $this->token;
        }

        $response = $this->request_json('POST', $this->realm_url('/protocol/openid-connect/token'), [], [
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientid,
            'client_secret' => $this->clientsecret,
        ], false);

        $token = (string)($response['access_token'] ?? '');
        if ($token === '') {
            throw new \Exception('Keycloak token response did not contain access_token.');
        }

        $this->log('Received Keycloak access token.');
        $this->token = $token;
        return $this->token;
    }

    /**
     * @param array<string, scalar> $query
     * @param array<string, scalar> $body
     * @return mixed
     */
    private function request_json(
        string $method, string $url, array $query = [], array $body = [],
        bool $authorize = true, bool $retryonunauthorized = true, bool $expectlist = true
    ) {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->request_json_once($method, $url, $query, $body, $authorize, $retryonunauthorized, $expectlist);
            } catch (\Exception $e) {
                if ($method !== 'GET' || $attempt >= 3 ||
                        !in_array($e->getCode(), [0, 408, 429, 500, 502, 503, 504], true)) {
                    throw $e;
                }
                $this->log("GET failed, retrying same page; attempt={$attempt}/3: " . $e->getMessage());
                sleep($attempt * 2);
            }
        }
    }

    private function request_json_once(
        string $method,
        string $url,
        array $query = [],
        array $body = [],
        bool $authorize = true,
        bool $retryonunauthorized = true,
        bool $expectlist = true
    ) {
        if ($query) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query, '', '&');
        }

        $headers = ['Accept: application/json'];
        if ($authorize) {
            $headers[] = 'Authorization: Bearer ' . $this->token();
        }

        $this->log("HTTP {$method} {$url}");
        $started = microtime(true);
        $curl = curl_init($url);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 20);
        curl_setopt($curl, CURLOPT_TIMEOUT, $this->requesttimeout);
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($body, '', '&'));
            curl_setopt($curl, CURLOPT_HTTPHEADER, array_merge($headers, [
                'Content-Type: application/x-www-form-urlencoded',
            ]));
        }

        $raw = curl_exec($curl);
        $errno = curl_errno($curl);
        $error = curl_error($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $contenttype = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
        curl_close($curl);
        $duration = number_format(microtime(true) - $started, 3, '.', '');
        $bytes = strlen((string)$raw);
        $this->log("HTTP {$method} completed: status={$status}, duration={$duration}s, bytes={$bytes}, errno={$errno}");

        if ($errno !== 0) {
            throw new \Exception("Keycloak request failed: method={$method}, url={$url}, errno={$errno}, error={$error}, duration={$duration}s, bytes={$bytes}");
        }
        if ($authorize && $retryonunauthorized && $status === 401) {
            $this->log('HTTP 401 received. Refreshing Keycloak token and retrying request once.');
            $this->token = null;
            return $this->request_json_once($method, $url, [], $body, true, false, $expectlist);
        }
        if ($status < 200 || $status >= 300) {
            throw new \Exception("Keycloak request returned HTTP {$status}: method={$method}, url={$url}, bytes={$bytes}", $status);
        }

        $decoded = json_decode((string)$raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Keycloak response is not valid JSON: ' . json_last_error_msg() .
                "; method={$method}, url={$url}, status={$status}, duration={$duration}s, bytes={$bytes}, contenttype={$contenttype}, sha256=" .
                hash('sha256', (string)$raw));
        }
        if ($expectlist && $method === 'GET' && substr(ltrim((string)$raw), 0, 1) !== '[') {
            throw new \Exception('Keycloak GET response must be a JSON list; url=' . $url);
        }

        return $decoded;
    }

    private function realm_url(string $path): string {
        return $this->baseurl . '/realms/' . rawurlencode($this->realm) . $path;
    }

    private function admin_url(string $path): string {
        return $this->baseurl . '/admin/realms/' . rawurlencode($this->realm) . $path;
    }

    private function log(string $message): void {
        if ($this->logger !== null) {
            ($this->logger)('[keycloak] ' . $message);
        }
    }
}
