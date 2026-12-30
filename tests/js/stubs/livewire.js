// Livewire's browser bundle ships inside its PHP package (vendor/livewire), which a test run does not install: app.js
// imports this in its place (vitest.config.js). The tests put a window.Livewire of their own where they need one.
