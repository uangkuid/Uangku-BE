<div>
    {{--
        Copy of `filament-panels::livewire.sidebar` (Filament 5.12) with the <nav> replaced: on desktop a
        navigation rail of categories beside a panel with the selected category's items (after
        m3.material.io); below `lg` the panel is Filament's drawer with every group. Keep the rest in
        step with the vendor view when Filament is upgraded.
    --}}
    @php
        use App\Livewire\StaffsusSidebar;
        use Filament\Enums\GlobalSearchPosition;
        use Filament\Support\Enums\IconSize;
        use Filament\Support\View\ComponentAttributeBag;
        use Illuminate\Contracts\Support\Htmlable;

        // Direct links (Dashboard) first, then categories in rail order.
        $navigation = collect(filament()->getNavigation())
            ->sortBy(fn ($group): int => blank($group->getLabel()) ? -1 : StaffsusSidebar::categoryPosition($group->getLabel()))
            ->values()
            ->all();
        $isRtl = __('filament-panels::layout.direction') === 'rtl';
        $isSidebarCollapsibleOnDesktop = filament()->isSidebarCollapsibleOnDesktop();
        $isSidebarFullyCollapsibleOnDesktop = filament()->isSidebarFullyCollapsibleOnDesktop();
        $hasTopbar = filament()->hasTopbar();
        $hasTenantMenu = filament()->hasTenancy() && filament()->hasTenantMenu();
        $hasGlobalSearchInSidebar = filament()->isGlobalSearchEnabled() && filament()->getGlobalSearchPosition() === GlobalSearchPosition::Sidebar;

        $categories = collect($navigation)->filter(fn ($group): bool => filled($group->getLabel()))->values();
        $directItems = collect($navigation)->filter(fn ($group): bool => blank($group->getLabel()))->flatMap(fn ($group): iterable => $group->getItems());
        $activeCategory = $categories->first(fn ($group): bool => $group->isActive());
        $categoryLabels = $categories->mapWithKeys(fn ($group): array => [
            StaffsusSidebar::categoryKey($group) => ($label = $group->getLabel()) instanceof Htmlable ? strip_tags($label->toHtml()) : $label,
        ]);
    @endphp

    {{-- format-ignore-start --}}
    <div
        x-data="filamentSidebar({
            hasTopNavigation: @js(filament()->hasTopNavigation()),
            isSidebarCollapsibleOnDesktop: @js($isSidebarCollapsibleOnDesktop),
            isSidebarFullyCollapsibleOnDesktop: @js($isSidebarFullyCollapsibleOnDesktop),
        })"
        @if ($isSidebarCollapsibleOnDesktop || $isSidebarFullyCollapsibleOnDesktop)
            x-cloak
        @else
            x-cloak="-lg"
        @endif
        x-bind:class="{ 'fi-sidebar-open': $store.sidebar.isOpen }"
        x-bind:inert="isHidden"
        x-effect="focusInitialNavigation()"
        x-on:keydown.tab="handleTab($event)"
        x-on:keydown.escape.document="handleEscape($event)"
        id="fi-main-sidebar"
        class="fi-sidebar fi-main-sidebar uk-railed-sidebar"
    >
        {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_START) }}

        <div class="fi-sidebar-header-ctn">
            <header class="fi-sidebar-header">
                {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_LOGO_BEFORE) }}

                <div class="fi-sidebar-header-logo-ctn">
                    @if ($homeUrl = filament()->getHomeUrl())
                        <a {{ \Filament\Support\generate_href_html($homeUrl) }}>
                            <x-filament-panels::logo />
                        </a>
                    @else
                        <x-filament-panels::logo />
                    @endif
                </div>

                {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_LOGO_AFTER) }}
            </header>
        </div>

        @if ($hasTenantMenu || $hasGlobalSearchInSidebar)
            <div class="fi-sidebar-header-controls">
                @if ($hasTenantMenu)
                    <x-filament-panels::tenant-menu />
                @endif

                @if ($hasGlobalSearchInSidebar)
                    @livewire(Filament\Livewire\GlobalSearch::class)
                @endif
            </div>
        @endif

        <nav
            aria-label="{{ __('filament-panels::layout.navigation.label') }}"
            x-data="{
                category: @js($activeCategory ? StaffsusSidebar::categoryKey($activeCategory) : null),
                firstCategory: @js($categories->isNotEmpty() ? StaffsusSidebar::categoryKey($categories->first()) : null),
                labels: @js($categoryLabels),

                init() {
                    {{-- Groups cannot be collapsed here: drop any state saved by Filament's own sidebar, which would still hide their items. --}}
                    this.$store.sidebar.collapsedGroups = null

                    {{-- A page outside every category (Home) shows the rail alone, like m3.material.io. --}}
                    if (! this.$store.sidebar.isMobile && this.category === null) {
                        this.$store.sidebar.close()
                    }

                    this.$watch('$store.sidebar.isOpen', (isOpen) => {
                        if (isOpen && this.category === null) {
                            this.category = this.firstCategory
                        }
                    })
                },

                isSelected(key, isCurrentPage) {
                    return this.$store.sidebar.isOpen ? this.category === key : isCurrentPage
                },

                select(key, event) {
                    if (this.$store.sidebar.isOpen && this.category === key) {
                        this.$store.sidebar.close()

                        return
                    }

                    this.category = key
                    this.$store.sidebar.open()

                    {{-- Opened from the keyboard (no pointer, so detail is 0): move focus into the panel. --}}
                    if (event?.detail === 0) {
                        this.$nextTick(() => {
                            [...document.querySelectorAll('#uk-rail-panel .fi-sidebar-item-btn')]
                                .find((link) => link.offsetParent !== null)
                                ?.focus()
                        })
                    }
                },
            }"
            class="fi-sidebar-nav uk-nav"
        >
            {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_NAV_START) }}

            <ul class="uk-rail">
                @foreach ($directItems as $item)
                    @php
                        $isItemActive = $item->isActive();
                    @endphp

                    <li>
                        <a
                            {{ \Filament\Support\generate_href_html($item->getUrl(), $item->shouldOpenUrlInNewTab()) }}
                            @if ($isItemActive)
                                aria-current="page"
                            @endif
                            @class(['uk-rail-item', 'uk-rail-item-selected' => $isItemActive])
                        >
                            <span class="uk-rail-indicator">
                                {{ \Filament\Support\generate_icon_html(($isItemActive ? $item->getActiveIcon() : null) ?? $item->getIcon(), size: IconSize::Large) }}
                            </span>
                            <span class="uk-rail-label">{{ $item->getLabel() }}</span>
                        </a>
                    </li>
                @endforeach

                @foreach ($categories as $group)
                    @php
                        $categoryKey = StaffsusSidebar::categoryKey($group);
                        $isCategoryActive = $group->isActive();
                        $categoryItems = collect($group->getItems())->flatten();
                        // A category with one menu has nothing to choose in its panel: the rail goes straight to it.
                        $directItem = ($categoryItems->count() === 1 && ! $isCategoryActive) ? $categoryItems->first() : null;
                    @endphp

                    <li>
                        @if ($directItem)
                            <a
                                {{ \Filament\Support\generate_href_html($directItem->getUrl(), $directItem->shouldOpenUrlInNewTab()) }}
                                x-bind:class="{ 'uk-rail-item-selected': isSelected(@js($categoryKey), false) }"
                                x-on:click="category = @js($categoryKey); $store.sidebar.open()"
                                class="uk-rail-item"
                            >
                        @else
                            <button
                                type="button"
                                id="{{ $categoryKey }}-tab"
                                aria-controls="uk-rail-panel"
                                @if ($isCategoryActive)
                                    aria-current="true"
                                @endif
                                x-bind:aria-expanded="$store.sidebar.isOpen && category === @js($categoryKey)"
                                x-bind:class="{ 'uk-rail-item-selected': isSelected(@js($categoryKey), @js($isCategoryActive)) }"
                                x-on:click="select(@js($categoryKey), $event)"
                                @class(['uk-rail-item', 'uk-rail-item-current' => $isCategoryActive, 'uk-rail-item-selected' => $isCategoryActive])
                            >
                        @endif
                            <span class="uk-rail-indicator">
                                {{ \Filament\Support\generate_icon_html(StaffsusSidebar::categoryIcon($group->getLabel()), attributes: new ComponentAttributeBag(['class' => 'uk-rail-icon-regular']), size: IconSize::Large) }}
                                {{ \Filament\Support\generate_icon_html(StaffsusSidebar::categoryIcon($group->getLabel(), isActive: true), attributes: new ComponentAttributeBag(['class' => 'uk-rail-icon-filled']), size: IconSize::Large) }}
                            </span>
                            <span class="uk-rail-label">{{ $group->getLabel() }}</span>
                        @if ($directItem)
                            </a>
                        @else
                            </button>
                        @endif
                    </li>
                @endforeach
            </ul>

            <div
                id="uk-rail-panel"
                x-bind:role="$store.sidebar.isMobile ? null : 'group'"
                x-bind:aria-labelledby="$store.sidebar.isMobile ? null : 'uk-rail-panel-heading'"
                class="uk-rail-panel"
            >
                <p id="uk-rail-panel-heading" class="uk-rail-panel-heading" x-text="labels[category] ?? ''"></p>

                <ul class="fi-sidebar-nav-groups">
                    @foreach ($navigation as $group)
                        @php
                            $hasLabel = filled($group->getLabel());
                            $categoryAttributes = new ComponentAttributeBag([
                                'x-show' => $hasLabel
                                    ? '$store.sidebar.isMobile || category === '.\Illuminate\Support\Js::from(StaffsusSidebar::categoryKey($group))
                                    : '$store.sidebar.isMobile',
                            ]);
                        @endphp

                        <x-filament-panels::sidebar.group
                            :active="$group->isActive()"
                            :collapsible="false"
                            :sidebar-collapsible="false"
                            :icon="$group->getIcon()"
                            :items="$group->getItems()"
                            :label="$group->getLabel()"
                            :attributes="\Filament\Support\prepare_inherited_attributes($group->getExtraSidebarAttributeBag())->merge($categoryAttributes->getAttributes())"
                        />
                    @endforeach
                </ul>
            </div>

            {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_NAV_END) }}
        </nav>

        @php
            $isAuthenticated = filament()->auth()->check();
            $hasDatabaseNotificationsInSidebar = filament()->hasDatabaseNotifications() && filament()->getDatabaseNotificationsPosition() === \Filament\Enums\DatabaseNotificationsPosition::Sidebar;
            $hasUserMenuInSidebar = filament()->hasUserMenu() && filament()->getUserMenuPosition() === \Filament\Enums\UserMenuPosition::Sidebar;
            $shouldRenderFooter = $isAuthenticated && ($hasDatabaseNotificationsInSidebar || $hasUserMenuInSidebar);
        @endphp

        @if ($shouldRenderFooter)
            <div class="fi-sidebar-footer">
                @if ($hasDatabaseNotificationsInSidebar)
                    @livewire(filament()->getDatabaseNotificationsLivewireComponent(), [
                        'lazy' => filament()->hasLazyLoadedDatabaseNotifications(),
                    ])
                @endif

                @if ($hasUserMenuInSidebar)
                    <x-filament-panels::user-menu />
                @endif
            </div>
        @endif

        {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_FOOTER) }}
    </div>
    {{-- format-ignore-end --}}

    <x-filament-actions::modals />
</div>
