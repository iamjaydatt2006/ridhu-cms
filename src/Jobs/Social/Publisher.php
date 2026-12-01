<?php

declare(strict_types=1);

namespace App\Jobs\Social;

use App\Jobs\AuthException;
use App\Jobs\PermanentException;
use App\Jobs\Queue;
use App\Jobs\Registry;
use App\Jobs\TransientException;
use App\Jobs\UnknownOutcomeException;

/**
 * The "social.publish" job: one post of one article on one platform.
 *
 * Payload: platform, caption (platform-specific), link, image (path inside the site or an absolute https URL), plus
 * anything the connector needs (account id, alt text). article_id belongs to the job row.
 *
 * Rules that make a retry safe:
 *  - The prepared caption and image live in the job payload. A retry never regenerates them.
 *  - Before the request leaves, the job is flagged "verify first". If the worker dies or the request times out, the
 *    flag stays, and the next attempt first LOOKS UP the post. It submits again only when the platform says the post
 *    is not there, or when the platform accepts an idempotency key (same key = at most one post).
 *  - If the outcome can be neither looked up nor made idempotent, the job stops as "failed / manual_check" instead of
 *    guessing: a person looks at the platform and either retries or cancels.
 *  - A job is "completed" only after the platform returned a post id.
 */
final class Publisher
{
    public const TYPE = 'social.publish';

    public static function register(): void
    {
        Registry::register(self::TYPE, [self::class, 'handle'], ['lease' => 180, 'max_attempts' => 6]);
    }

    /** Queue one post. The idempotency key (article + platform + variant) makes queuing twice harmless. @param array<string,mixed> $payload @return array{id:int,created:bool,status:string} */
    public static function enqueue(int $articleId, string $platform, array $payload, ?int $runAt = null, string $variant = 'default'): array
    {
        $platform = strtolower($platform);
        return Queue::enqueue(self::TYPE, ['platform' => $platform] + $payload, [
            'article_id' => $articleId, 'service' => $platform, 'run_at' => $runAt ?? time(),
            'idempotency_key' => 'social:' . $platform . ':' . $articleId . ':' . $variant,
        ]);
    }

    /** @param array<string,mixed> $job @return array{external_id:string,external_url?:string,result:array<string,mixed>} */
    public static function handle(array $job): array
    {
        $d = (array) $job['data'];
        $platformName = strtolower((string) ($d['platform'] ?? ''));
        $caption = trim((string) ($d['caption'] ?? ''));
        if ($platformName === '' || $caption === '') {
            throw new PermanentException('The job has no platform or no caption.', 'bad_payload');
        }
        if (!empty($job['external_id'])) {                      // finished earlier, completion not recorded: nothing to send
            return ['external_id' => (string) $job['external_id'], 'external_url' => (string) ($job['external_url'] ?? ''), 'result' => ['already_published' => true]];
        }
        $platform = Platforms::get($platformName);
        if ($platform === null) {
            throw new PermanentException('No connector is installed for "' . $platformName . '". Connect the account, then retry the job.', 'no_connector');
        }
        $image = (string) ($d['image'] ?? '');
        if ($image !== '' && !preg_match('#^https://#i', $image)) {
            $abs = defined('APP_ROOT') ? realpath(APP_ROOT . '/' . ltrim($image, '/')) : false;
            $root = defined('APP_ROOT') ? realpath(APP_ROOT) : false;
            if ($abs === false || $root === false || !str_starts_with($abs, $root . DIRECTORY_SEPARATOR) || !is_file($abs) || filesize($abs) === 0) {
                throw new PermanentException('The prepared image is missing or empty: ' . basename($image) . '. Restore it and retry; nothing was posted.', 'asset_missing');
            }
        }

        $platform->checkAccount($d);                            // AuthException = token problem, not a network problem
        $key = (string) $job['idempotency_key'] !== '' ? (string) $job['idempotency_key'] : 'job:' . $job['id'];

        if ((int) $job['verify_first'] === 1) {
            if ($platform->supportsLookup()) {
                $found = $platform->findPost($key, $d);
                if ($found !== null && !empty($found['id'])) {
                    return self::done($found, ['recovered_by_lookup' => true]);
                }
                // certainly not there: submitting is safe
            } elseif (!$platform->supportsIdempotencyKey()) {
                throw new PermanentException('An earlier attempt may have posted, and this platform can neither be searched nor deduplicate. Check the account for the post, then retry (if it is not there) or cancel (if it is).', 'manual_check');
            }
        }

        Queue::setVerifyFirst($job, true);                      // from here a crash or timeout leaves the outcome unknown
        try {
            $r = $platform->publish($key, $d);
        } catch (UnknownOutcomeException $e) {
            throw $e;                                           // flag stays set
        } catch (AuthException | PermanentException | TransientException $e) {
            Queue::setVerifyFirst($job, false);                 // refused before anything was created
            throw $e;
        } catch (\Throwable $e) {
            throw new UnknownOutcomeException('The request ended without an answer: ' . $e->getMessage(), 'no_answer', 0, $e);
        }
        if (empty($r['id'])) {
            throw new UnknownOutcomeException('The platform answered without a post id, so the post is not confirmed.', 'unconfirmed');
        }
        return self::done($r, []);
    }

    /** @param array{id:string,url?:string} $r @param array<string,mixed> $extra @return array{external_id:string,external_url?:string,result:array<string,mixed>} */
    private static function done(array $r, array $extra): array
    {
        return ['external_id' => (string) $r['id'], 'external_url' => (string) ($r['url'] ?? ''), 'result' => ['platform_response_id' => (string) $r['id']] + $extra];
    }
}
