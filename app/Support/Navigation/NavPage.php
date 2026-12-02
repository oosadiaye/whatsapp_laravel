<?php

declare(strict_types=1);

namespace App\Support\Navigation;

use App\Models\User;
use Closure;
use Illuminate\Support\Str;

/**
 * One link inside a module: where it goes, who may see it, when it counts as the current page, and its live badge.
 */
final class NavPage
{
    /**
     * @param  list<string>  $icon  SVG path data (one entry per <path>)
     * @param  list<string>  $abilities  the person needs ANY of these; empty means everyone signed in
     * @param  list<string>  $active  route-name patterns that highlight this link (e.g. "campaigns.*")
     * @param  string|null  $badge  a NavBadges key
     * @param  Closure|null  $when  extra switch (e.g. a feature flag); false hides the link for everyone
     * @param  list<string>  $alsoRequires  abilities the person needs ALL of, on top of $abilities (a link nested under another permission)
     */
    public function __construct(
        public readonly string $label,
        public readonly string $route,
        public readonly array $icon,
        public readonly array $abilities = [],
        public readonly array $active = [],
        public readonly ?string $badge = null,
        public readonly ?Closure $when = null,
        public readonly array $alsoRequires = [],
    ) {}

    public function isVisibleTo(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if ($this->when !== null && ! ($this->when)()) {
            return false;
        }
        foreach ($this->alsoRequires as $ability) {
            if (! $user->can($ability)) {
                return false;
            }
        }
        if ($this->abilities === []) {
            return true;
        }

        foreach ($this->abilities as $ability) {
            if ($user->can($ability)) {
                return true;
            }
        }

        return false;
    }

    public function isActive(?string $routeName): bool
    {
        return $routeName !== null && $this->active !== [] && Str::is($this->active, $routeName);
    }
}
