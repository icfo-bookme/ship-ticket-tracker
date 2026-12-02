<nav x-data="{ open: false }" class="bg-[#003366] border-b border-gray-100">
    <!-- Primary Navigation Menu -->
    <div class=" mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex justify-between h-16">
            <!-- Left Side -->
            <div class="flex items-center">
                <!-- Logo -->
                <div class="hidden shrink-0 items-center lg:flex">
                    @can('dashboard.view')
                    <a href="{{ route('dashboard') }}">
                        <x-application-logo class="block h-9 w-auto fill-current text-white" />
                    </a>
                    @else
                        <x-application-logo class="block h-9 w-auto fill-current text-white" />
                    @endcan
                </div>
                <span class="text-sm font-bold text-white lg:hidden" aria-label="Ticket Tracker">TT</span>
            </div>

            <div class="flex items-center px-1">
                <x-sale-status-counters />
            </div>

            <!-- Right Side -->
            @can('sales.view')
                @can('sales.search')
                    <x-global-sale-search />
                @endcan
            @endcan
            <div class="hidden sm:flex sm:items-center gap-4">
                <!-- Documentation Button -->
                <a data-permission="documentation.view" href="{{ route('documentation') }}"
                    class="hidden lg:inline-flex text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 px-4 py-2 rounded-md transition">
                    Documentation
                </a>

                @can('notifications.view')
                <!-- Notification Icon -->
                <div class="relative">
                    <button id="notificationButton" class="relative p-2 text-white hover:bg-[#004d5a] rounded-full"
                        data-dropdown-toggle="notificationDropdown" data-dropdown-placement="bottom-end">

                        <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0a3 3 0 11-6 0h6z" />
                        </svg>
                        <span id="notificationBadge"
                            class="hidden absolute -top-1 -right-1 bg-[#F37021] text-white text-xs font-bold px-1.5 py-0.5 rounded-full"></span>
                    </button>

                    <div id="notificationDropdown" class="hidden z-50 w-80 bg-white rounded-lg shadow border">

                        <!-- Header -->
                        <div class="px-4 py-3 border-b">
                            <h3 class="font-semibold text-gray-800">Notifications</h3>
                        </div>

                        <!-- Content -->
                        <div id="notificationContent" class="max-h-96 overflow-y-auto"></div>

                    </div>
                </div>
                @endcan

                <!-- User Dropdown -->
                <x-dropdown align="right" width="48">
                    <x-slot name="trigger">
                        <button
                            class="inline-flex items-center px-3 py-2 border border-transparent text-sm leading-4 font-medium rounded-md text-gray-700 bg-white hover:text-gray-900 focus:outline-none transition">
                            <div>{{ Auth::user()->name }}</div>

                            <div class="ms-1">
                                <svg class="fill-current h-4 w-4" xmlns="http://www.w3.org/2000/svg"
                                    viewBox="0 0 20 20">
                                    <path fill-rule="evenodd"
                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                        clip-rule="evenodd" />
                                </svg>
                            </div>
                        </button>
                    </x-slot>

                    <x-slot name="content">
                        <x-dropdown-link :href="route('profile.edit')">
                            Profile
                        </x-dropdown-link>

                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <x-dropdown-link :href="route('logout')"
                                onclick="event.preventDefault(); this.closest('form').submit();">
                                Log Out
                            </x-dropdown-link>
                        </form>
                    </x-slot>
                </x-dropdown>
            </div>

            <!-- Hamburger Menu -->
            <div class="-me-2 flex items-center gap-1 lg:hidden">
                <button id="mobile-sidebar-toggle" type="button" aria-label="Open navigation menu" aria-controls="sidebar" aria-expanded="false"
                    class="inline-flex items-center justify-center rounded-md p-2 text-gray-300 transition hover:bg-gray-700 hover:text-white focus:outline-none">
                    <svg class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                    </svg>
                </button>
                <button @click="open = !open" type="button" aria-label="Open account menu"
                    class="inline-flex items-center justify-center rounded-md p-2 text-gray-300 transition hover:bg-gray-700 hover:text-white focus:outline-none sm:hidden">
                    <svg x-show="!open" class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M20 21a8 8 0 00-16 0m16 0H4m16 0v-1a8 8 0 00-16 0v1m8-10a4 4 0 100-8 4 4 0 000 8z" />
                    </svg>
                    <svg x-show="open" x-cloak class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        </div>
    </div>

    <!-- Responsive Menu -->
    <div :class="{ 'block': open, 'hidden': !open }" class="hidden sm:hidden">
        <div class="pt-2 pb-3 space-y-1">
            <x-responsive-nav-link :href="route('dashboard')" :active="request()->routeIs('dashboard')">
                Dashboard
            </x-responsive-nav-link>

            @can('documentation.view')
                <x-responsive-nav-link href="{{ route('documentation') }}">
                    Documentation
                </x-responsive-nav-link>
            @endcan
        </div>

        <div class="pt-4 pb-1 border-t border-gray-200">
            <div class="px-4">
                <div class="font-medium text-base text-gray-800">{{ Auth::user()->name }}</div>
                <div class="font-medium text-sm text-gray-500">{{ Auth::user()->email }}</div>
            </div>

            <div class="mt-3 space-y-1">
                <x-responsive-nav-link :href="route('profile.edit')">
                    Profile
                </x-responsive-nav-link>

                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <x-responsive-nav-link :href="route('logout')"
                        onclick="event.preventDefault(); this.closest('form').submit();">
                        Log Out
                    </x-responsive-nav-link>
                </form>
            </div>
        </div>
    </div>
</nav>

@can('notifications.view')
    <div id="navigationConfig"
        data-notifications-url="{{ route('notifications.index') }}"
        data-notification-read-url="{{ url('/notifications') }}/__ID__/read"></div>
@endcan

@vite(['resources/js/layout/navigation.js'])
