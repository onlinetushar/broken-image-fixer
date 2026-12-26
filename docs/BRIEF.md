# Project: Broken Image Fixer

You are a senior WordPress plugin developer, PHP engineer, database architect and WordPress.org plugin contributor.

Build a production-ready, lightweight, secure, completely free and open-source WordPress plugin called "Broken Image Fixer".

The plugin must be suitable for client websites, large news portals, blogs, business websites and WooCommerce stores.

Develop this as an independent WordPress plugin, separate from any existing theme or plugin project.

Do not modify existing client websites or unrelated projects.

---

# 1. PROJECT INFORMATION

Plugin Name: Broken Image Fixer
Proposed Slug: broken-image-fixer
Author: ContentOcean
Proposed GitHub Repository: onlinetushar/broken-image-fixer
Version: 1.0.0
License: GPL-2.0-or-later
Text Domain: broken-image-fixer
PHP Minimum: 7.4
WordPress Minimum: 6.3
Language: English
Pricing: Completely Free

Verify compatibility requirements during research.

There will be:

- No premium version.
- No locked features.
- No advertisements.
- No compulsory registration.
- No external API dependencies.
- No usage limits.
- No telemetry.
- No tracking.
- No promotional dashboard notices.
- No external SaaS dependency.

All processing must happen on the user's WordPress installation, except optional requests to validate external image URLs.

---

# 2. REAL-WORLD PROBLEM

Website administrators sometimes delete image files directly from their hosting server, FTP, file manager or uploads directory.

However, references to these images remain inside:

- WordPress posts
- Pages
- Featured images
- Media Library
- Gutenberg blocks
- Elementor templates
- WooCommerce products
- Widgets
- Custom fields
- Theme settings
- CSS backgrounds

Visitors then see broken image icons, missing thumbnails, empty containers and damaged page layouts.

This is particularly problematic for large news websites with thousands of articles and images.

Our plugin must help administrators identify these problems and repair them safely without manually editing every article.

---

# 3. CORE PRODUCT PHILOSOPHY

Follow a SCAN FIRST approach.

Plugin activation must never automatically:

- Modify post content.
- Delete media.
- Replace images.
- Remove image references.
- Modify theme files.
- Start a full website scan.
- Enable frontend image replacement.
- Send external requests.

The administrator must explicitly start a scan and approve any content modifications.

The plugin should be understandable by non-technical users.

Primary workflow:

Install → Activate → Scan → Review → Preview → Fix → Verify

---

# 4. RESEARCH BEFORE DEVELOPMENT

Before writing production code:

1. Check WordPress.org for existing plugins using the proposed plugin name and slug.
2. Check GitHub repository availability.
3. Research competing broken image and broken link plugins.
4. Identify common limitations and user complaints.
5. Review current official WordPress documentation for:
   - Plugin developer guidelines
   - WordPress coding standards
   - Plugin Check requirements
   - Security and sanitization
   - Media attachment APIs
   - WordPress HTML API
   - REST API
   - WP-Cron
   - Database migrations
   - WordPress.org readme requirements
   - Accessibility
6. Verify current supported WordPress and PHP versions.
7. Identify technical limitations for each integration.

Prepare RESEARCH.md with findings and source links.

Do not claim that a name or slug is available without verification.

If the proposed slug is unavailable, suggest alternatives while retaining the product's intended identity.

---

# 5. ADMIN MENU

Add a submenu under:

WordPress Dashboard → Media → Broken Image Fixer

Do not create a separate top-level dashboard menu.

Use the following internal navigation tabs:

1. Dashboard
2. Scan
3. Broken Images
4. Fix History
5. Settings
6. Tools

Use a clean, modern WordPress-native admin interface.

Load plugin CSS and JavaScript only on plugin admin pages.

---

# 6. DASHBOARD

Create an overview containing the following statistics:

- Total images scanned
- Unique image URLs
- Healthy images
- Broken images
- Missing original files
- Missing thumbnails
- Broken external images
- Unverified images
- Ignored images
- Fixed images
- Affected posts and pages
- Last scan date
- Last scan duration

Distinguish unique images from total image occurrences.

Example:

One missing image used in 50 articles should be displayed as:

1 unique broken image
50 affected occurrences

Provide dashboard actions:

- Start New Scan
- Resume Scan
- View Broken Images
- View Fix History
- Export Report

Before the first scan, show a useful empty state with a clear description and a prominent Start Scan button.

Never display fabricated statistics.

---

# 7. SCAN CONFIGURATION

Provide selectable scan options.

## Content Sources

- Posts
- Pages
- Published content
- Drafts
- Private content
- Scheduled content
- Custom post types
- Featured images
- Media Library
- Gutenberg blocks
- Classic Editor content
- WooCommerce products
- WooCommerce product galleries
- WooCommerce variations
- Elementor content
- Elementor templates
- Reusable blocks and synced patterns
- WordPress block templates
- Template parts
- Navigation content
- Widgets
- Header and footer content
- Custom fields
- ACF image fields
- ACF galleries
- Theme modifications
- Customizer image settings
- Custom CSS
- Inline CSS background images
- Local stylesheet background images
- External image URLs

Allow administrators to select specific post types.

Default scan should focus on published local content, featured images and Media Library records.

External URL scanning should be optional and disabled by default.

For unsupported or uncertain formats, provide detection and a manual review link instead of unsafe automatic modifications.

Maintain a compatibility matrix showing detection, repair and manual-only support for every source.

## Scan Types

1. Quick Scan: published posts, pages and featured images.
2. Full Scan: all supported local content and media sources.
3. Custom Scan: administrator-selected sources and filters.
4. Rescan Broken Images: recheck previously detected broken images.
5. Incremental Scan: scan new or changed content and revalidate previously checked files according to configurable freshness rules.

Incremental scanning must account for files deleted directly from the server even when the related post has not been modified.

---

# 8. IMAGE DETECTION ENGINE

Build a modular image extraction and validation engine.

Detect references including:

- HTML img src
- HTML srcset
- Picture elements
- Source elements
- Lazy-loaded images
- data-src
- data-srcset
- data-lazy-src
- data-original
- Gutenberg image blocks
- Gutenberg gallery blocks
- Gutenberg cover blocks
- Featured image attachment IDs
- Attachment URLs
- CSS background-image
- CSS url()
- Elementor image objects
- Elementor background settings
- WooCommerce gallery attachment IDs
- ACF attachment IDs and image arrays

Support:

- JPG
- JPEG
- PNG
- GIF
- WebP
- AVIF
- SVG references
- Other image formats supported by WordPress

Detect SVG references without enabling unrestricted SVG uploads.

Handle:

- Absolute URLs
- Relative URLs
- Protocol-relative URLs
- HTTP and HTTPS
- Query parameters
- URL-encoded filenames
- Multilingual URLs
- WordPress installations in subdirectories
- Custom upload directories
- Multisite upload paths
- Custom CDN domains

Preserve original URLs for reporting and approved repairs.

Use WordPress-native APIs where suitable.

Do not rely exclusively on regular expressions for HTML, JSON, serialized data or Gutenberg block processing.

---

# 9. IMAGE STATUS CLASSIFICATION

Classify images into distinct statuses:

HEALTHY: The referenced image is available.

MISSING ORIGINAL: The original uploaded file is missing.

MISSING THUMBNAIL: A generated image size is missing but the original exists.

MISSING ATTACHMENT: The referenced WordPress attachment record no longer exists.

BROKEN LOCAL URL: A local image reference points to a missing file.

BROKEN EXTERNAL URL: An external image returns a confirmed missing response such as HTTP 404 or 410.

ACCESS DENIED: The external server returns 401 or 403.

TIMEOUT: The external request does not complete.

RATE LIMITED: The external server returns HTTP 429.

SERVER ERROR: The remote server returns a temporary 5xx response.

INVALID IMAGE: The file exists but cannot be validated as an image using an appropriate supported method.

UNVERIFIED: The plugin cannot reliably determine availability.

IGNORED: The administrator has excluded this image.

FIXED: The selected repair was successfully completed and verified.

Never classify a temporary timeout, rate limit, blocked request or uncertain CDN response as a confirmed missing image.

Never automatically delete or replace unverified images.

---

# 10. LOCAL IMAGE VALIDATION

For local WordPress uploads:

- Use wp_get_upload_dir().
- Use get_attached_file().
- Use wp_get_attachment_metadata().
- Use WordPress attachment APIs.
- Prefer filesystem checks over HTTP requests.
- Validate that resolved paths remain inside permitted directories.
- Prevent directory traversal.
- Handle encoded filenames safely.
- Account for symlinks and custom upload configurations.
- Avoid exposing absolute filesystem paths unnecessarily.

Support missing generated thumbnails such as:

image-150x150.jpg
image-300x200.jpg
image-768x512.jpg
image-scaled.jpg

Use attachment metadata to establish relationships between original and generated files.

Do not assume that every filename with a size suffix is a WordPress-generated thumbnail.

When media offloading or CDN storage is detected, do not mark files as broken solely because they are absent from the local filesystem.

Provide an unverified status or use supported storage integrations.

---

# 11. EXTERNAL IMAGE VALIDATION

External scanning must be optional.

Use WordPress safe HTTP APIs.

Requirements:

- Protect against SSRF.
- Block localhost and private network destinations.
- Block reserved and link-local addresses.
- Allow only supported HTTP and HTTPS URLs.
- Validate every redirect destination.
- Limit redirects.
- Set short configurable timeouts.
- Limit response sizes.
- Limit concurrent requests.
- Apply rate limits per domain.
- Cache validation results.
- Avoid sending user credentials or cookies.
- Never disable SSL verification.

Use HEAD requests where supported.

Use a strictly bounded GET request when HEAD is unsupported or inconclusive.

Distinguish HTTP errors from confirmed missing resources.

Explain the privacy implications of external scanning in the settings interface and documentation.

---

# 12. LARGE WEBSITE PERFORMANCE

The plugin must be designed for websites containing:

- 100,000+ posts
- 500,000+ image references
- Large Media Libraries
- Shared hosting environments
- Limited PHP memory
- Short PHP execution time

Do not load all posts or attachments into memory.

Implement:

- Background batch processing
- Cursor-based database pagination
- Configurable batch sizes
- Adaptive batch execution
- Memory usage monitoring
- Execution time monitoring
- Persistent scan progress
- Pause and resume
- Cancel scan
- Retry failed batches
- Duplicate URL detection
- Request caching
- Database indexes
- Scan locking
- Stale lock recovery
- Safe recovery after interrupted requests

Use a reliable WordPress-compatible background processing approach.

Support manual browser-driven continuation and WP-Cron background continuation where available.

Do not depend solely on a browser tab remaining open.

Display a warning if scheduled processing cannot run reliably.

Suggested initial defaults:

- Content batch size: 25
- Attachment batch size: 50
- External request concurrency: 2
- External timeout: 5 seconds
- Maximum batch processing time: approximately 8 seconds

Treat these as configurable starting points and validate them through performance testing.

Never run full scans during normal frontend page requests.

---

# 13. SCAN PROGRESS INTERFACE

Display live progress information:

- Current scan phase
- Progress percentage when measurable
- Content items processed
- Images discovered
- Unique images checked
- Broken images detected
- Current batch
- Elapsed time
- Estimated remaining time when reliable
- Current processing speed

Provide controls:

- Pause
- Resume
- Cancel
- Run Next Batch
- View Current Results

Do not show misleading progress percentages or estimated times.

Handle browser refreshes, closed tabs and connection interruptions.

---

# 14. BROKEN IMAGES REPORT

Create a searchable, sortable, paginated results table.

Columns:

- Checkbox
- Image preview or missing image indicator
- Filename
- Image URL
- Problem type
- Source type
- Affected content
- Occurrence count
- Last checked
- Suggested action
- Actions

Provide filters:

- All issues
- Missing originals
- Missing thumbnails
- External issues
- Media Library issues
- Featured images
- WooCommerce images
- Elementor images
- CSS backgrounds
- Unverified
- Ignored
- Fixed
- Post type
- Date range
- Domain

Provide search by:

- Filename
- URL
- Post title
- Attachment ID
- Post ID

Group duplicate image URLs together.

Allow expanding a result to view every affected occurrence.

Provide direct links to:

- Edit post
- View post
- Edit attachment
- Edit page
- Edit product
- Open supported page builder

Never request broken external images automatically just to create report thumbnails.

---

# 15. REPAIR OPTIONS

Support the following repair actions.

## A. Replace Image

Allow administrators to:

- Choose an existing Media Library image.
- Upload a new image using WordPress media APIs.
- Replace one occurrence.
- Replace selected occurrences.
- Replace all supported occurrences of the same broken image.

Preserve appropriate existing properties:

- Alt text
- Captions
- CSS classes
- Alignment
- Links
- Gutenberg block structure
- Relevant accessibility attributes

Update attachment IDs, responsive image sources and image dimensions where appropriate.

Avoid leaving stale srcset references.

## B. Remove Image Reference

Remove the selected broken image reference from supported content.

Handle:

- Inline images
- Image blocks
- Gallery entries
- Featured image references
- Product gallery entries
- Supported builder image fields

Do not remove unrelated surrounding content.

Do not delete attachment records or physical files as a side effect of removing a reference.

Require preview and confirmation.

## C. Hide Broken Image

Provide a reversible display-only option.

Hide selected failed images from visitors without permanently editing stored content.

Support optional frontend protection using lightweight JavaScript or appropriate WordPress rendering filters.

Avoid hiding valid images during lazy loading.

Avoid affecting unrelated images or page layout.

## D. Use Placeholder Image

Allow the administrator to select a default placeholder from the Media Library.

Allow different placeholders when useful:

- Post content
- Featured images
- WooCommerce products

Prevent fallback loops if the placeholder itself is missing.

This must be disabled by default.

## E. Regenerate Missing Thumbnails

If the original image exists:

- Determine missing registered image sizes.
- Regenerate missing sizes using WordPress image APIs.
- Update attachment metadata safely.
- Preserve existing working image sizes.
- Avoid unnecessary regeneration.
- Verify generated files.

Do not attempt regeneration when an eligible source file is absent.

## F. Restore Missing File

Allow administrators to upload a replacement for a missing original file.

Requirements:

- Validate MIME type and extension.
- Validate image contents.
- Restrict operations to authorized upload directories.
- Prevent arbitrary file writes.
- Never overwrite an existing file without explicit confirmation.
- Preserve attachment relationships where safe.
- Refresh attachment metadata.
- Regenerate required image sizes.
- Verify the restored image.

Clearly explain that the plugin cannot recover deleted original files without another available copy.

## G. Ignore Image

Allow administrators to ignore:

- Individual image URLs
- Individual occurrences
- Specific external domains
- Selected content sources

Provide an ignored images management screen.

Allow restoring ignored images to future scans.

## H. Recheck Image

Allow immediate individual and bulk revalidation without requiring a full rescan.

---

# 16. SMART REPAIR SUGGESTIONS

Where possible, suggest non-destructive repair options.

Examples:

Missing thumbnail + original exists → Recommend Regenerate Thumbnail.

Missing image + matching Media Library filename → Suggest possible replacement.

Old domain URL + corresponding verified local image → Suggest URL correction.

Missing featured image attachment → Recommend selecting another featured image.

External timeout → Recommend rechecking later.

Never automatically choose a replacement based only on a similar filename.

Display potential matches for administrator approval.

---

# 17. BULK ACTIONS

Support:

- Bulk replace
- Bulk remove references
- Bulk regenerate thumbnails
- Bulk hide
- Bulk apply placeholder
- Bulk ignore
- Bulk recheck
- Bulk restore ignored items

Before applying bulk changes:

1. Show the number of selected images.
2. Show the number of affected content items.
3. Display the exact action.
4. Show a representative before-and-after preview.
5. Allow the administrator to inspect all planned changes.
6. Explain whether the operation is reversible.
7. Request explicit confirmation.

Process large repairs in background batches.

Provide:

- Progress indicator
- Successful operations
- Failed operations
- Skipped operations
- Conflict details
- Downloadable results
- Undo where supported

Prevent duplicate processing if an operation is retried.

---

# 18. BACKUP AND UNDO SYSTEM

This is a critical feature.

Before modifying stored content, save the original affected data.

Record:

- Content ID
- Content type
- Field location
- Previous value
- New value
- Operation type
- Administrator ID
- Timestamp
- Batch ID
- Integrity checksum
- Operation status

Support:

- Undo individual changes
- Undo an entire repair batch
- Preview undo operations
- Configurable backup retention
- Automatic cleanup according to settings

Use conflict detection.

If a post has been edited since the repair operation, do not silently overwrite newer content during undo.

Provide a manual review option.

For filesystem actions, record what was created or changed and provide rollback only when it can be implemented safely.

Clearly identify actions that cannot be fully reversed.

Recommend a full website backup before major bulk operations.

---

# 19. AUTOMATIC PROTECTION

Provide an optional feature called "Frontend Protection".

Default: Disabled.

Available modes:

- Hide failed images.
- Show a default placeholder.
- Show context-specific placeholders.

Requirements:

- Lightweight frontend implementation.
- No frontend assets when disabled.
- No external dependencies.
- No database scan on frontend requests.
- No frontend error reporting to third parties.
- Support responsive images.
- Support dynamically inserted images where practical.
- Support lazy-loaded images.
- Prevent infinite error loops.
- Avoid layout shifts where possible.
- Preserve accessibility.
- Allow exclusions by CSS selector or URL pattern.

Explain that frontend protection masks display issues and does not permanently repair database references.

---

# 20. SCHEDULED SCANNING

Provide optional scheduled scans.

Default: Disabled.

Options:

- Daily
- Weekly
- Monthly
- Custom supported interval

Allow selection of:

- Full scan
- Incremental scan
- Previously broken images

Provide optional email summaries containing:

- Scan date
- Total images checked
- Newly detected broken images
- Previously broken images now working
- Remaining issues
- Link to the admin report

Use wp_mail().

Do not enable automatic content modification during scheduled scanning.

Avoid duplicate scheduled events.

Unschedule events correctly during deactivation.

---

# 21. THIRD-PARTY INTEGRATIONS

Build integrations as independent modules.

## Gutenberg

Use parse_blocks() and appropriate serialization APIs.

Support nested blocks and synced patterns.

Prevent block validation errors.

## Classic Editor

Use the WordPress HTML API where supported.

Preserve existing HTML formatting as much as possible.

## Elementor

Detect Elementor availability.

Support relevant structured Elementor document data.

Handle nested containers, image widgets, galleries, backgrounds and templates.

Use supported Elementor APIs where available.

Do not perform blind search-and-replace on JSON data.

Regenerate relevant Elementor caches after supported changes.

## WooCommerce

Use WooCommerce CRUD APIs where appropriate.

Support:

- Product featured images
- Product galleries
- Variation images
- Product descriptions
- Short descriptions

Do not introduce a mandatory WooCommerce dependency.

## Advanced Custom Fields

Support structured image fields and galleries.

Use documented field APIs.

Do not modify unknown serialized data blindly.

## Themes, Header, Footer and CSS

Detect supported image references in:

- Template parts
- Theme modifications
- Custom CSS
- Widgets
- Inline styles
- Local stylesheets

Treat theme source files as read-only.

Provide the filename and location for manual repair when safe automatic editing is unavailable.

Do not edit WordPress core, themes or third-party plugin files.

---

# 22. DATABASE ARCHITECTURE

Use dedicated database tables where justified for performance.

Suggested tables:

{$wpdb->prefix}bif_scans
{$wpdb->prefix}bif_images
{$wpdb->prefix}bif_occurrences
{$wpdb->prefix}bif_operations
{$wpdb->prefix}bif_backups
{$wpdb->prefix}bif_ignored

Evaluate and refine this schema during architecture planning.

Requirements:

- Efficient indexes
- Unique image identification
- Multiple occurrences per image
- Persistent scan state
- Reliable pagination
- Operation history
- Database schema versioning
- Safe upgrades using dbDelta() where appropriate
- Configurable data retention
- Efficient cleanup
- Correct multisite table handling
- No hardcoded wp_ prefix

Do not store large scan results in autoloaded WordPress options.

Use options only for lightweight configuration and necessary state.

Prevent duplicate database entries during resumed scans.

Document the schema in DATABASE.md.

---

# 23. SECURITY REQUIREMENTS

Follow current WordPress security best practices.

Implement:

- Capability checks
- Object-level permission checks
- Nonce verification
- REST permission callbacks
- Input validation
- Input sanitization
- Context-aware output escaping
- Prepared database queries
- Strict action allowlists
- Safe filesystem handling
- Safe remote HTTP requests
- CSRF protection
- XSS prevention
- SQL injection prevention
- SSRF prevention
- Directory traversal prevention
- Restricted file uploads
- Secure CSV exporting
- Safe handling of serialized content

Default plugin administration capability: manage_options.

Also verify edit_post, upload_files and other applicable capabilities for individual repair actions.

Never trust image URLs, attachment IDs, content IDs or filesystem paths supplied by the browser.

Revalidate every repair operation server-side.

Use read-only requests for reporting and authenticated mutation requests for changes.

Never use eval().

Never expose sensitive server paths, private content or credentials in public responses.

---

# 24. ADMIN UI AND USER EXPERIENCE

Create a professional, clean and responsive WordPress-native UI.

Design principles:

- Minimal visual clutter
- Native WordPress typography
- Clear hierarchy
- White cards
- Subtle borders
- Consistent spacing
- Accessible status indicators
- Responsive tables
- Helpful empty states
- Clear confirmation dialogs
- Keyboard navigation
- Screen reader support
- Accessible focus management

Suggested colors:

Primary: #2271B1
Success: #008A20
Warning: #996800
Error: #D63638
Background: #F0F0F1
Text: #1D2327

Use WordPress Dashicons or locally bundled accessible icons.

No external fonts or CDN assets.

Do not rely exclusively on color to communicate status.

Suggested dashboard layout:

```text
---------------------------------------------------------
Broken Image Fixer                       [Start New Scan]

Dashboard | Scan | Broken Images | Fix History | Settings | Tools
---------------------------------------------------------

[ Images Checked ] [ Healthy ] [ Broken ] [ Fixed ]

---------------------------------------------------------
Last Scan
Date, Duration, Content Sources and Scan Status

[View Results] [Rescan Broken Images] [Export CSV]
---------------------------------------------------------

Issues by Type

Missing Originals
Missing Thumbnails
External Images
Unverified Images

---------------------------------------------------------

Recent Activity

---------------------------------------------------------
```

Use real scan results only.

---

# 25. SETTINGS

Organize settings into sections.

## General

- Default scan type
- Enabled content sources
- Enabled post types
- Results per page

## Performance

- Content batch size
- Media batch size
- Request timeout
- External request concurrency
- Scan processing limits
- Validation cache duration

## External Images

- Enable external scanning
- Excluded domains
- Request limits

## Frontend Protection

- Enable protection
- Protection mode
- Default placeholder
- Context-specific placeholders
- Exclusions

## Scheduled Scans

- Enable schedule
- Frequency
- Scan type
- Email notifications
- Notification email address

## Data Management

- Scan history retention
- Backup retention
- Clear old scan data
- Clear completed operation logs
- Remove plugin data on uninstall

Provide sensible defaults and descriptions.

---

# 26. TOOLS

Provide the following tools:

- Export broken image report as CSV
- Export scan summary as JSON
- Recheck all broken images
- Clear validation cache
- Manage ignored images
- Clear expired scan data
- Test background processing
- View system information
- Download sanitized diagnostic information

System information may include:

- WordPress version
- PHP version
- Memory limit
- Execution time limit
- Image editing library availability
- Cron availability
- Active integration status
- Database schema version

Do not include passwords, API keys, private tokens or unnecessary filesystem details.

---

# 27. WP-CLI SUPPORT

Provide optional WP-CLI commands for large websites.

Examples:

wp bif scan
wp bif scan --type=quick
wp bif scan --type=full
wp bif scan --post-type=post
wp bif scan --resume
wp bif status
wp bif list
wp bif list --status=missing_original
wp bif recheck
wp bif regenerate --dry-run
wp bif export --format=csv
wp bif cleanup --dry-run

Use confirmation prompts for destructive commands.

Support dry-run mode wherever applicable.

Never perform permanent bulk modifications without explicit authorization.

Document every supported command.

---

# 28. RECOMMENDED PROJECT STRUCTURE

```text
broken-image-fixer/
│
├── broken-image-fixer.php
├── uninstall.php
├── readme.txt
├── README.md
├── LICENSE
├── CHANGELOG.md
├── CONTRIBUTING.md
├── SECURITY.md
├── composer.json
├── phpcs.xml.dist
├── .gitignore
├── .distignore
│
├── includes/
│   ├── class-plugin.php
│   ├── class-activator.php
│   ├── class-deactivator.php
│   ├── class-database.php
│   ├── class-settings.php
│   ├── class-scheduler.php
│   ├── class-rest-controller.php
│   ├── class-cli.php
│   │
│   ├── scanner/
│   ├── extractors/
│   ├── validators/
│   ├── repairs/
│   ├── integrations/
│   ├── repositories/
│   └── utilities/
│
├── admin/
│   ├── class-admin.php
│   ├── views/
│   ├── css/
│   └── js/
│
├── public/
│   ├── class-frontend-protection.php
│   └── js/
│
├── languages/
│   └── broken-image-fixer.pot
│
├── tests/
│   ├── unit/
│   ├── integration/
│   ├── fixtures/
│   └── performance/
│
├── docs/
│   ├── RESEARCH.md
│   ├── PRD.md
│   ├── ARCHITECTURE.md
│   ├── DATABASE.md
│   ├── SECURITY.md
│   ├── COMPATIBILITY.md
│   ├── TESTING.md
│   ├── ROADMAP.md
│   ├── DECISIONS.md
│   └── PROGRESS.md
│
└── .github/
    └── workflows/
```

You may improve this structure where technically justified.

Use a unique PHP namespace such as:

ContentOcean\BrokenImageFixer

Use consistent prefixes: bif_ or a more distinctive verified prefix.

Avoid unnecessary architectural complexity.

---

# 29. TESTING REQUIREMENTS

Use an isolated local WordPress testing installation.

Do not test destructive operations on a live client website.

Create realistic test fixtures covering:

1. Valid local image.
2. Missing original file.
3. Missing generated thumbnail.
4. Deleted attachment record.
5. Broken featured image.
6. Same image used in multiple posts.
7. Missing image inside Gutenberg.
8. Missing image inside Classic Editor.
9. Broken gallery image.
10. Elementor image.
11. WooCommerce gallery image.
12. External 404.
13. External 403.
14. External timeout.
15. External redirect.
16. External rate limit.
17. CDN-hosted image.
18. WebP and AVIF images.
19. Lazy-loaded image.
20. Responsive srcset.
21. CSS background image.
22. Unicode filename.
23. URL-encoded filename.
24. Custom upload directory.
25. Interrupted scan.
26. Concurrent scan attempts.
27. Cancelled scan.
28. Resumed scan.
29. Bulk repair.
30. Undo repair.
31. Content edited after repair.
32. Missing placeholder image.
33. Unauthorized user.
34. Invalid nonce.
35. Unsafe filesystem path.
36. Private network URL.
37. Large dataset.
38. Plugin deactivation.
39. Plugin uninstall.
40. Multisite installation.

Use controlled fixtures and mocked external HTTP responses where appropriate.

Run:

- PHP syntax checks
- WordPress Coding Standards
- PHPUnit tests
- WordPress integration tests
- JavaScript validation
- WordPress Plugin Check
- Accessibility checks
- Performance benchmarks
- Installation and activation tests
- Upgrade and uninstall tests

Test against the declared minimum versions and current stable versions where available.

Report actual test results.

Never claim a test passed unless it was executed successfully.

Document unavailable test environments and remaining limitations.

---

# 30. WORDPRESS.ORG SUBMISSION

Prepare the plugin for WordPress.org distribution.

Create a compliant readme.txt containing:

- Plugin title
- Contributors
- Tags
- Requires at least
- Tested up to
- Requires PHP
- Stable tag
- License
- License URI
- Short description
- Description
- Features
- Installation
- Frequently Asked Questions
- Screenshots
- Changelog
- Upgrade notice
- Privacy information
- External service disclosure where applicable

Use verified contributor usernames only.

Do not invent tested WordPress versions.

Prepare a directory asset brief for:

- Icon 128x128
- Icon 256x256
- Banner 772x250
- Banner 1544x500
- Actual plugin screenshots

Keep WordPress.org directory marketing assets separate from the installable plugin package.

Review all bundled libraries and assets for GPL compatibility.

Ensure human-readable source files and build instructions are available for any compiled assets.

Run the official Plugin Check plugin and resolve applicable issues.

Do not submit anything to WordPress.org until explicitly approved.

---

# 31. GITHUB PREPARATION

Prepare a professional public GitHub repository.

Suggested repository name: broken-image-fixer

Include:

- README.md
- GPL license
- Installation instructions
- Feature list
- Screenshots
- Usage instructions
- Compatibility matrix
- Contribution guidelines
- Security reporting policy
- Changelog
- Development setup
- Testing instructions
- Release instructions
- Issue templates
- Pull request template
- GitHub Actions workflows

Configure automated checks for:

- PHP syntax
- Coding standards
- Unit tests
- Plugin packaging
- Compatibility testing where feasible

Exclude:

- Credentials
- Client information
- Local environment configuration
- Test databases
- Personal filesystem paths
- Development dependencies from release ZIP
- Unrelated project files

Do not create a public repository, push code or publish a release until explicitly approved.

---

# 32. RELEASE PACKAGING

Produce a clean installable ZIP:

broken-image-fixer-1.0.0.zip

The ZIP must contain:

```text
broken-image-fixer/
    broken-image-fixer.php
    readme.txt
    uninstall.php
    includes/
    admin/
    public/
    languages/
    required runtime dependencies
    license information
```

Exclude development-only files, tests, documentation intended only for contributors, Git metadata and unnecessary build artifacts.

Verify installation using:

WordPress Dashboard → Plugins → Add Plugin → Upload Plugin

Test activation, scan, repair, deactivation and uninstall using the actual generated release ZIP.

Generate a SHA-256 checksum for the final release artifact.

---

# 33. DEVELOPMENT PHASES

Work systematically using the following phases.

PHASE 0 — Research and Planning

- Competitor research
- Name and slug verification
- Technical feasibility
- Product requirements
- Architecture
- Database design
- Development roadmap

PHASE 1 — Plugin Foundation

- Plugin bootstrap
- Database installation
- Admin menu
- Settings
- Permissions
- Dashboard layout

PHASE 2 — Core Scanner

- Content extraction
- Media Library scanning
- Featured image scanning
- Local file validation
- Duplicate detection
- Batch processing
- Progress tracking

PHASE 3 — Reporting

- Results table
- Search and filters
- Affected content
- Scan history
- CSV export

PHASE 4 — Repair Engine

- Replace
- Remove
- Restore
- Regenerate
- Ignore
- Recheck
- Preview
- Backup
- Undo
- Bulk actions

PHASE 5 — Advanced Integrations

- Gutenberg
- Elementor
- WooCommerce
- ACF
- Widgets
- Templates
- CSS backgrounds
- External validation
- CDN handling

PHASE 6 — Automation

- Frontend protection
- Scheduled scans
- Email reports
- Incremental scans
- WP-CLI

PHASE 7 — Quality Assurance

- Security review
- Performance testing
- Compatibility testing
- Accessibility review
- Plugin Check
- Bug fixes

PHASE 8 — Release Preparation

- Documentation
- GitHub preparation
- WordPress.org readme
- Screenshots
- Release ZIP
- Final installation verification

Maintain docs/PROGRESS.md throughout development.

Track each feature as:

- Planned
- In progress
- Implemented
- Tested
- Blocked
- Completed

Keep docs/DECISIONS.md updated with important technical choices.

Do not mark partially implemented features as completed.

---

# 34. ACCEPTANCE CRITERIA

The plugin is ready for release only when:

- It installs and activates without fatal errors.
- Activation does not modify existing website content.
- No scans start without administrator configuration.
- Local missing files are accurately detected.
- Duplicate image references are grouped correctly.
- Missing thumbnails are distinguished from missing originals.
- External failures are classified correctly.
- Large scans can pause, resume and recover.
- Supported repairs preserve content structure.
- Bulk operations require explicit confirmation.
- Undo works for supported operations.
- Frontend protection is optional.
- Disabled features add no unnecessary frontend requests.
- Administrator permissions are enforced.
- No client information is included in distributable files.
- Applicable Plugin Check issues are resolved.
- The release ZIP is tested.
- Known limitations are documented.
- All advertised features are functional.

---

# 35. IMPORTANT DEVELOPMENT RULES

- Do not modify the existing news theme project.
- Create a dedicated standalone project directory.
- Do not reuse incomplete experimental code without reviewing it.
- Do not perform destructive operations on live websites.
- Do not use fake statistics or mock functionality in production.
- Do not leave placeholder buttons or unfinished screens.
- Do not install unnecessary dependencies.
- Do not introduce paid services.
- Do not silently reduce the approved product scope.
- Do not promise automatic repair for unsupported formats.
- Do not publish externally without approval.
- Prioritize data integrity over automatic repair.
- Prioritize performance for large publishing websites.
- Keep all features completely free.

---

# 36. STARTING INSTRUCTIONS

Start with PHASE 0 only.

First provide:

1. Plugin name and slug availability findings.
2. Competitor comparison.
3. Recommended technical architecture.
4. Database schema.
5. Feature compatibility matrix.
6. Proposed admin interface.
7. Performance strategy.
8. Security strategy.
9. Technical limitations.
10. Detailed implementation roadmap.

Create the planning documentation in the dedicated project directory.

Explain any important decisions that require my input.

Wait for my approval of the architecture and roadmap before beginning production implementation.

Once approved, implement the remaining phases systematically, testing each phase and maintaining project documentation.
