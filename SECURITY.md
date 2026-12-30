# Security Policy

## Supported Versions

| Version | Security Fixes |
|---------|---------------|
| 1.x     | ✅ Active      |

## Reporting a Vulnerability

**Do not open a public GitHub issue for security vulnerabilities.**

Report security issues by email to **usman@zentiqlabs.com** with the subject line:

```
[fast-pdf] Security Vulnerability Report
```

Include:

- A description of the vulnerability and the conditions required to trigger it.
- The affected version(s).
- Steps to reproduce or a proof-of-concept (where safe to share).
- Your assessment of impact and severity.

You will receive an acknowledgement within **48 hours** and a resolution timeline within **7 days**. We follow responsible disclosure: a CVE and public advisory are issued after a fix is released, crediting the reporter unless they prefer anonymity.

---

## Security Architecture

### How the package isolates Chromium

`fast-pdf` renders HTML by launching a local headless Chromium binary as a **child process** of the PHP worker. The HTML is written to a temporary file, Chromium prints it to a second temporary file, and both are deleted afterwards.

Chromium's command-line print mode has no switch that restricts `file://` access, and the package does not currently block it. A rendered document can read any file the Chromium process can read, for example through `<iframe src="file:///etc/passwd">`. **Only render HTML that you trust or have sanitized**, and run Chromium under a low-privilege account (see below).

Versions 1.0.0 to 1.1.2 passed `--disable-local-file-access`, `--allow-file-access-from-files=false` and `--disable-web-security=false` to Chromium. These switches do not provide the protection their names suggest. Chromium decides whether a switch is active by its presence, not its value, so the `=false` forms are not a reliable way to keep a protection on. They were removed in 1.1.3. If you relied on them, rely on the measures below instead.

When a header, footer or page numbers are requested, Chromium is driven over the DevTools Protocol. It listens on a random port bound to `127.0.0.1` for the duration of that render. The port has no authentication, so another local user on a shared host could connect to it during that window. On shared hosts, run renders inside a container or an isolated network namespace.

---

## Production Security Recommendations

### 1. Run Chromium under a dedicated non-root system account

Never execute Chromium as `root`. Create a dedicated system user with no login shell and no write access to application directories:

```bash
useradd --system --no-create-home --shell /sbin/nologin chromium-renderer
```

Configure PHP-FPM (or your application server) to spawn Chromium under this account, or use a separate queue worker that runs under it.

### 2. Escape all user-supplied content before rendering

`fast-pdf` makes no attempt to sanitize HTML. Any string passed to `fromHtml()` or rendered by `fromFile()` is forwarded verbatim to Chromium. If the HTML contains user input, sanitize it first:

```php
// Strip disallowed tags and attributes before generating the PDF
$safeHtml = strip_tags($userInput, ['p', 'b', 'i', 'ul', 'li', 'br']);

$pdf->fromHtml($safeHtml)->save('/var/output/doc.pdf');
```

For richer HTML, use a purpose-built HTML sanitizer library rather than relying on `strip_tags`.

### 3. Do not rely on `allow_local_file_access`

The `allow_local_file_access` configuration key is reserved and currently has no effect on how Chromium is launched. Keep secrets such as `.env` files and private keys unreadable by the account that runs Chromium, and never render HTML that comes from a user, an API call or any external system without sanitizing it.

### 4. Disable outbound network access for untrusted renders

Chromium command-line flags cannot reliably stop a rendered page from requesting remote URLs. When rendering untrusted HTML, block egress at the operating-system level instead:

- In Docker, attach the renderer to a network with no outbound access or use `--network none` for a dedicated worker.
- On a host, use firewall rules scoped to the rendering account.
- Block access to cloud metadata endpoints such as `169.254.169.254`.

For the strongest isolation, run the renderer in a container with no internet egress, a read-only filesystem and a dedicated temporary directory.

### 5. Use the `containerized` flag correctly

The `containerized` config key adds `--no-sandbox` and `--disable-setuid-sandbox` to the Chromium invocation. These flags **disable the OS user-namespace sandbox**. Only set this to `true` when:

- Chromium is running inside a Docker container where the Linux sandbox cannot be used.
- The container itself provides equivalent isolation (network policies, seccomp profiles, read-only filesystem mounts).

**Never** set `containerized => true` on bare-metal or VM deployments — the sandbox provides meaningful defence in depth against renderer exploits.

### 6. Restrict the temporary directory

The package writes intermediate HTML and PDF files to `temp_dir` (default: `sys_get_temp_dir()`). In production, point this to a dedicated directory with permissions restricted to the rendering process:

```bash
mkdir -p /var/run/fast-pdf-tmp
chown chromium-renderer:chromium-renderer /var/run/fast-pdf-tmp
chmod 700 /var/run/fast-pdf-tmp
```

```php
$pdf = new FastPdf(['temp_dir' => '/var/run/fast-pdf-tmp']);
```

---

## Changelog of Security-Relevant Changes

| Version | Change |
|---------|--------|
| 1.0.0   | Initial release; `containerized` flag required to add sandbox-bypass flags. Passed `--disable-local-file-access`, `--allow-file-access-from-files=false` and `--disable-web-security=false`, which did not provide the intended protection |
| 1.1.3   | Removed the ineffective file-access and web-security switches; documentation now states that `file://` access is not restricted and that untrusted HTML must be sanitized |
