<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Models\StatusPage;
use InvalidArgumentException;

/** Create a status page for a project, or update one of its own. */
class SaveStatusPage
{
    public const SLUG_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{1,58})[a-z0-9]$/';

    /**
     * @param  array{name: string, slug: string, is_public?: bool, intro?: string|null}  $attributes
     *
     * @throws InvalidArgumentException
     */
    public function __invoke(Project $project, array $attributes, ?StatusPage $page = null): StatusPage
    {
        if ($page !== null && $page->project_id !== $project->id) {
            throw new InvalidArgumentException('That status page belongs to another project.');
        }

        $name = trim($attributes['name']);
        $slug = strtolower(trim($attributes['slug']));
        $intro = trim((string) ($attributes['intro'] ?? ''));

        if ($name === '' || mb_strlen($name) > StatusPage::MAX_NAME) {
            throw new InvalidArgumentException('A status page needs a name of 1 to '.StatusPage::MAX_NAME.' characters.');
        }

        if (preg_match(self::SLUG_PATTERN, $slug) !== 1 || str_contains($slug, '--')) {
            throw new InvalidArgumentException('The address must be 3 to 60 lowercase letters, digits and single hyphens, not starting or ending with a hyphen.');
        }

        if (in_array($slug, StatusPage::RESERVED_SLUGS, true)) {
            throw new InvalidArgumentException('That address is reserved. Choose another.');
        }

        $taken = StatusPage::query()
            ->where('slug', $slug)
            ->when($page !== null, fn ($q) => $q->whereKeyNot($page->id))
            ->exists();

        if ($taken) {
            throw new InvalidArgumentException('That address is already in use. Choose another.');
        }

        if (mb_strlen($intro) > StatusPage::MAX_INTRO) {
            throw new InvalidArgumentException('The introduction can be at most '.StatusPage::MAX_INTRO.' characters.');
        }

        $values = [
            'name' => $name,
            'slug' => $slug,
            'is_public' => (bool) ($attributes['is_public'] ?? false),
            'intro' => $intro === '' ? null : $intro,
        ];

        if ($page === null) {
            return StatusPage::create(['project_id' => $project->id] + $values);
        }

        $page->update($values);

        return $page;
    }
}
