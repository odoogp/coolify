<?php

namespace App\Support\GitSync;

use Illuminate\Support\Collection;

/**
 * The commit a GitHub push delivered: what GetCloud shows on the row and reports back to GitHub.
 */
final readonly class GitCommit
{
    public function __construct(
        public string $sha,
        public string $message = '',
        public string $author = '',
        public string $url = '',
    ) {}

    /**
     * @param  array<string, mixed>|\ArrayAccess<string, mixed>|Collection<string, mixed>  $payload
     */
    public static function fromPushPayload(mixed $payload): ?self
    {
        $sha = (string) (data_get($payload, 'head_commit.id') ?: data_get($payload, 'after') ?: '');
        if (preg_match('/\A[0-9a-f]{7,64}\z/i', $sha) !== 1 || trim($sha, '0') === '') {
            return null;
        }

        $message = trim((string) data_get($payload, 'head_commit.message', ''));
        $author = trim((string) (data_get($payload, 'head_commit.author.username')
            ?: data_get($payload, 'head_commit.author.name')
            ?: data_get($payload, 'pusher.name', '')));
        $url = (string) data_get($payload, 'head_commit.url', '');

        return new self(
            sha: strtolower($sha),
            message: mb_substr(strtok($message, "\n") ?: '', 0, 200),
            author: mb_substr($author, 0, 120),
            url: str_starts_with($url, 'https://') ? $url : '',
        );
    }

    /**
     * Parses GitCheckout::headCommand() output.
     */
    public static function fromLogLine(string $output): ?self
    {
        $line = trim((string) strtok($output, "\n"));
        [$sha, $author, $message] = array_pad(explode("\t", $line, 3), 3, '');

        return preg_match('/\A[0-9a-f]{40}\z/', $sha) === 1
            ? new self($sha, mb_substr($message, 0, 200), mb_substr($author, 0, 120))
            : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $sha = (string) ($data['sha'] ?? '');
        if ($sha === '') {
            return null;
        }

        return new self($sha, (string) ($data['message'] ?? ''), (string) ($data['author'] ?? ''), (string) ($data['url'] ?? ''));
    }

    /**
     * @return array{sha: string, message: string, author: string, url: string}
     */
    public function toArray(): array
    {
        return ['sha' => $this->sha, 'message' => $this->message, 'author' => $this->author, 'url' => $this->url];
    }

    public function shortSha(): string
    {
        return substr($this->sha, 0, 7);
    }

    /**
     * Columns shared by odoo_environment_branches and service_git_syncs.
     *
     * @return array{last_commit_sha: string, last_commit_message: string, last_commit_author: string}
     */
    public function columns(): array
    {
        return [
            'last_commit_sha' => $this->sha,
            'last_commit_message' => $this->message,
            'last_commit_author' => $this->author,
        ];
    }
}
