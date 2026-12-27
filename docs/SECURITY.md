# Security design

This is the design for the plugin. The public vulnerability-reporting policy will be a separate root `SECURITY.md` in Phase 8.

| Risk | Protection |
|---|---|
| Unauthorised use | `manage_options` for every screen and route, plus `edit_post`, `upload_files` or the relevant permission for each repaired item |
| Forged requests | REST nonce for all changes; changes never use GET |
| Browser tampering | The browser sends record IDs and an approved plan ID. The server reloads all URLs, paths and content |
| SQL injection | Prepared queries; fixed lists for sort columns and filters |
| Script injection | Escape on output; JavaScript inserts text, not HTML |
| Path traversal | Reject null bytes and `..`, resolve the real path, and require it to stay inside approved upload folders |
| Symlinks | Allowed for reads only when the target is an approved root; never followed for writes outside uploads |
| Unsafe upload | WordPress upload API, matching extension and type, image decode check, no SVG restore |
| Unsafe serialized data | Unknown objects are never decoded or edited; reported as manual |
| Unsafe CSV | Cells starting with `=`, `+`, `-`, `@`, tab or return are neutralised |
| Data exposure | No server paths or secrets in responses or diagnostics |
| Repeated requests | Unique operation keys and database locks |
| Approving something else | Only the person who made a plan can approve it, with the exact fingerprint shown. A plan that failed cannot be resumed |
| Lost permission | Repairs run as the approver. Their access is checked again before every turn and every item |
| Theme settings, widgets and CSS | Need `edit_theme_options` or `edit_css`, checked for every change |
| Scheduled scans | Read only. No scheduled task can start a repair |
| WP-CLI repairs | Need `--user=` with an administrator, and ask before starting unless `--yes` is given |
| Overwriting a file | New files are placed only where none exists. Replacing a damaged file needs a separate tick, and a copy up to 1 MB is kept |

## External image checks
Off until an administrator enables them. The setting explains that other servers will see this site's IP address and the image address.

For each request:
1. Allow only HTTP and HTTPS on standard ports, with no username or password.
2. Run WordPress's URL check and our own check of every resolved IPv4 and IPv6 address. Our block cannot be relaxed by another plugin's filter.
3. Connect only to the checked address, to stop DNS changes between check and request. Without cURL, or with a WordPress proxy, the checks stay off.
   Short, hexadecimal and octal spellings of number addresses are refused.
4. Follow at most 3 redirects ourselves, checking each one again.
5. Send no cookies or logins, and keep SSL verification on.
6. Try HEAD, then a GET capped at 64 KB when needed.
7. Use a generic user agent that does not include the site address.

8. Ask one website about one image at a time, at most 60 requests a minute unless changed. Stop after "too many requests" or three timeouts in a row.

Only 404 and 410, from a normal GET request, count as confirmed missing.

## Review, 27 December 2026
Every route, form, download and file-writing path was read and tested, as part of development, not by an outside auditor.

- Every route refuses everyone but administrators, and every form and download needs its own nonce.
- Hostile filters, unsafe paths, private addresses, stored objects and malformed uploads are refused.
- Five faults were found and fixed: an undo that did not verify the file it wrote, lost backslashes in photo details, an error page after a malformed upload, an error on a null byte in a path, and an undo refused without reason when WordPress's own path contains `..`.

Results are in [TESTING.md](TESTING.md). The checks are repeated by `tests/integration/Security_Test.php`.
