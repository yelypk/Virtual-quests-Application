# Stage 7.6 — XSS and browser response security

## Threat and design

User-provided names, quest titles, descriptions, task text, options, answers,
reviews and file names are plain text, not rich HTML. Preserve valid UTF-8 data
in the database and JSON API. Do not HTML-encode it before storage, HTML-decode
it in the browser, insert it with raw HTML APIs, or rely on a blacklist of words
such as "script". React JSX text interpolation performs context-appropriate
escaping. New URL, HTML, CSS and DOM sinks need their own security review.

The API emits relative private-media routes, not storage paths or external links.
The client validates avatar and task-media URLs before handing them to img/video.
Only the canonical endpoint for that task ID is accepted. This is defense in
depth: Laravel policies and media validation remain authoritative. Local image
previews may use a locally created and revoked blob URL; API data may not choose
one.

## Response policies

Laravel middleware is prepended globally, and the exception-response hook also
applies the same headers. Success, validation failure, authentication failure,
authorization errors, throttling, CSRF errors and private binary responses are
covered inside Laravel. The API never hosts the SPA. Its CSP prohibits content
loading, framing, form submission and scripts, and sandboxes direct navigations.
Existing private/no-store and media content-type/disposition behavior is retained.

The built React SPA has a different, enforcing CSP: default deny; external
first-party JS/CSS only (no unsafe-inline or unsafe-eval); same-origin fetch,
images and video; blob URLs only for images; no plugins, frames, workers,
alternate base URLs, or third-party form submissions. The region/point
overlays set individual CSSOM properties from numeric coordinates; do not
replace these with HTML style attributes, cssText, or raw style markup.
Development mode uses Vite Refresh and dynamic styles, so the dev server
intentionally does not enforce CSP. Both dev and preview use the other response
headers and default to loopback when run directly.

Both applications set nosniff, DENY framing, no-referrer, same-origin CORP,
restricted camera/microphone/geolocation/payment permissions, and disable the
obsolete browser XSS filter. Do not enable HSTS on local HTTP. TLS and HSTS
belong to the actual HTTPS deployment configuration.

This is a restrictive origin-based allowlist, not a nonce/hash-based strict
CSP. It cannot protect against malicious trusted same-origin JavaScript or
compromised dependencies. CSP is a second layer, not a substitute for escaping.

## Local verification

In terminal 1, run the existing Laravel backend as usual:
```bash
cd backend
php artisan config:clear
php artisan test
php artisan serve
```

In terminal 2:
```bash
cd frontend
npm ci
npm run test:security
npm run preview
```

Open http://127.0.0.1:4173 (or the exact preview URL printed by Vite).
The preview server is for local testing only. Test on a development database.

- Open the browser Network panel, reload the page, and inspect the document's
  Content-Security-Policy **response** header, not just the API header.
- Register/login, create a quest whose title is literal markup such as
  `<b>test</b>`, and verify the title is displayed as text, not formatting.
- Create an image-point task and verify the selected rectangle, then play the
  quest and select a point. Check the avatar and a normalized video if the video
  worker is running.
- Check browser console for **unexpected** CSP violations. Vite preview must
  not require weakening script-src or styles to function.

HTTP checks from another terminal (while both servers run):
```bash
curl -sI http://127.0.0.1:4173/
curl -si http://127.0.0.1:4173/api/v1/csrf
```
The SPA CSP and API sandbox CSP must differ. Do not circulate tokens or cookies
printed by curl.

The automated frontend suite builds the SPA, checks canonical URLs, exercises
a real React quest card's escaping, checks HTTP headers on the built entry and
SPA history fallback, checks the production include for drift, and confirms
the preview proxy preserves the API policy. Actual browser interaction and
the end-to-end authenticated app flow still require the above smoke test.

## Production hosting (not the development Compose stack)

Serve the built `frontend/dist` over the same HTTPS origin as `/api/`.
Configure all API routes to Laravel's public entry point (no static SPA fallback
for API requests); private media must not be exposed as separate static files.

For Nginx, `deploy/nginx/spa-security.conf` is a response-header include, not a
complete server configuration. Install it and include it in every SPA/static
location that can serve the frontend, including an internal history fallback.
Example inside an existing HTTPS server block with a dist root:
```nginx
location / {
    include /etc/nginx/snippets/spa-security.conf;
    try_files $uri $uri/ /index.html;
}
```
Keep the Laravel API location separate, preserving the backend's response
headers. Nginx add_header inheritance can change when adding headers in nested
locations: validate the deployed headers on the document, errors, static assets
and API/media. Edge-generated error pages need appropriate headers too.
Never expose Vite dev/preview or PHP's development server publicly. A separate
deployment review must configure real TLS, HSTS, trusted proxies and
production error handling (APP_DEBUG=false), and test the final public origin.

References:
- https://cheatsheetseries.owasp.org/cheatsheets/Content_Security_Policy_Cheat_Sheet.html
- https://cheatsheetseries.owasp.org/cheatsheets/HTTP_Headers_Cheat_Sheet.html
- https://cheatsheetseries.owasp.org/cheatsheets/Cross_Site_Scripting_Prevention_Cheat_Sheet.html
- https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Content-Security-Policy/style-src-attr
