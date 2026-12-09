# app/Modules

One folder per feature module, M01 Foundation to M16 Education (spec/01 section 3). Each module has Http/Controllers, Http/Requests, Http/Resources, Actions, Services, Models, Policies, Events, Listeners, Jobs, Data and its own routes.php. A module uses another module only through that module's public Actions or Events, never its Models (architecture tests). Empty until WP-03.
