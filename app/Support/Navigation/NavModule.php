<?php

declare(strict_types=1);

namespace App\Support\Navigation;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * A tile on the home screen: a named group of pages with its own icon and colour.
 */
final class NavModule
{
    /**
     * @param  list<string>  $icon  SVG path data
     * @param  list<NavPage>  $pages
     * @param  list<string>  $extraRoutes  more route patterns that belong to this module (sub-pages with no link of their own)
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $hue,
        public readonly array $icon,
        public readonly array $pages,
        public readonly array $extraRoutes = [],
    ) {}

    /** @return list<NavPage> */
    public function visiblePages(?User $user): array
    {
        return array_values(array_filter($this->pages, fn (NavPage $page): bool => $page->isVisibleTo($user)));
    }

    public function isVisibleTo(?User $user): bool
    {
        return $this->visiblePages($user) !== [];
    }

    /** The route a click on the tile opens: the first page this person can see. */
    public function landingRoute(?User $user): ?string
    {
        return $this->visiblePages($user)[0]->route ?? null;
    }

    /** Does this route name belong to the module (so the sidebar shows this module's pages)? */
    public function owns(?string $routeName): bool
    {
        if ($routeName === null) {
            return false;
        }

        $patterns = $this->extraRoutes;
        foreach ($this->pages as $page) {
            $patterns = [...$patterns, ...$page->active];
        }

        return $patterns !== [] && Str::is($patterns, $routeName);
    }
}
