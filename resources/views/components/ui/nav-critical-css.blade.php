{{--
Critical inline CSS for sidebar navigation.
Prevents FOUC: nav text appears in the correct color on first paint,
before the external CSS bundle (loaded via @vite) downloads and parses.

Light mode: body inherits text-secondary-900 (near-black).
Dark mode: body inherits text-secondary-50 (near-white).
Without this inline block, nav text flashes black/white for ~100ms
until the external CSS overrides with the correct muted colors.

Values are hardcoded from the design system tokens in app.css @theme.
If tokens change, update these values to match.

Include in <head> BEFORE @vite() in admin, partner, staff layouts.
--}}
<style>
    .nav-link-text-default{color:oklch(0.28 0.004 250);font-weight:500}
    .nav-link-text-active{color:oklch(0.40 0.14 240);font-weight:600}
    .nav-link-icon-default{color:oklch(0.65 0.010 250)}
    .nav-link-icon-active{color:oklch(0.50 0.14 240)}
    .nav-group-label{color:oklch(0.65 0.010 250)}
    .dark .nav-link-text-default{color:oklch(0.65 0.010 250)}
    .dark .nav-link-text-active{color:oklch(0.80 0.12 240)}
    .dark .nav-link-icon-default{color:oklch(0.50 0.010 250)}
    .dark .nav-link-icon-active{color:oklch(0.70 0.14 240)}
    .dark .nav-group-label{color:oklch(0.50 0.010 250)}
</style>
