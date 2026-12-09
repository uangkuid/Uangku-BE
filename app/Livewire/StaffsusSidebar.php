<?php

namespace App\Livewire;

use Filament\Livewire\Sidebar;
use Filament\Navigation\NavigationGroup;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;

/**
 * Staffsus sidebar: on desktop a navigation rail of categories (navigation groups) beside a panel
 * listing the selected category's items, after m3.material.io. Mobile keeps Filament's drawer.
 */
class StaffsusSidebar extends Sidebar
{
    /**
     * Fluent icon per category, keyed by `staffsus/navigation.groups.*`, in rail order (daily work
     * first, administration last). Kept out of `NavigationGroup::icon()` because Filament refuses
     * group icons when the items have icons too.
     *
     * @var array<string, string>
     */
    public const CATEGORY_ICONS = [
        'operations' => 'arrow-swap-24',
        'users' => 'people-24',
        'categories' => 'grid-24',
        'security' => 'shield-checkmark-24',
        'staff_management' => 'people-settings-24',
        'settings' => 'settings-24',
    ];

    private const FALLBACK_ICON = 'apps-24';

    /**
     * The Fluent icon of a category, regular or filled.
     */
    public static function categoryIcon(string|Htmlable|null $label, bool $isActive = false): string
    {
        $key = self::categoryTranslationKey($label);

        $icon = $key === null ? self::FALLBACK_ICON : self::CATEGORY_ICONS[$key];

        return 'fluentui-'.$icon.($isActive ? '' : '-o');
    }

    /**
     * The position of a category in the rail; unknown categories go last.
     */
    public static function categoryPosition(string|Htmlable|null $label): int
    {
        $key = self::categoryTranslationKey($label);

        return $key === null ? PHP_INT_MAX : array_search($key, array_keys(self::CATEGORY_ICONS), true);
    }

    /**
     * The `staffsus/navigation.groups.*` key whose translation is this label, if any.
     */
    private static function categoryTranslationKey(string|Htmlable|null $label): ?string
    {
        $label = $label instanceof Htmlable ? strip_tags($label->toHtml()) : (string) $label;

        foreach (array_keys(self::CATEGORY_ICONS) as $key) {
            if (__("staffsus/navigation.groups.{$key}") === $label) {
                return $key;
            }
        }

        return null;
    }

    /**
     * A stable DOM-safe key for a category.
     */
    public static function categoryKey(NavigationGroup $group): string
    {
        $label = $group->getLabel();
        $label = $label instanceof Htmlable ? $label->toHtml() : (string) $label;

        return 'uk-cat-'.substr(md5($label), 0, 8);
    }

    #[Unexposed]
    public function render(): View
    {
        return view('filament.staffsus.sidebar');
    }
}
