=== AudioLinter – Podcast Loudness Check & Audio Normalization ===
Contributors: schweizerle
Tags: podcast, audio, loudness, normalize, lufs
Requires at least: 6.4
Tested up to: 7.0
Requires PHP: 8.1
Stable tag: 1.0.39
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Check podcast loudness (LUFS) and normalize audio to broadcast targets — inside the WordPress editor.

== Description ==

AudioLinter helps WordPress teams review spoken-word audio before publishing. It adds an editorial workflow to the WordPress admin so editors can upload or select an audio file, run automated checks, and review actionable quality feedback without leaving the post editor.

AudioLinter is built for podcast, radio, newsroom, and editorial teams that need fast and repeatable audio quality control.

Key benefits:

* Automated Audio QC for spoken-word publishing workflows
* Loudness normalization guidance based on podcast-friendly target ranges
* Silence Detection to catch Dead Air and playback interruptions
* Clear pass/fail feedback for loudness, peaks, and silent sections
* Optional repair workflows for plans that include audio fixing

= Try it before you install =

You can check a file without installing anything: the free loudness check at
https://audiolinter.com/tools/loudness-check measures an episode against Apple
Podcasts, Spotify, YouTube or EBU R128 — inside your own browser tab. Nothing is
uploaded, no account is needed, and it is the same EBU R128 / ITU-R BS.1770-4
calculation this plugin uses.

The plugin adds what a browser tab cannot: repair, handling many files, and the
result stored on the post so the next editor sees it.

AudioLinter uses an external service to process audio.

External service details:

* Service endpoint: https://api.audiolinter.com
* Purpose: secure upload, audio analysis, status polling, and optional repair processing
* Required for core plugin features: yes
* Terms of Service: https://audiolinter.com/terms
* Privacy Policy: https://audiolinter.com/datenschutz

Depending on the feature you use, the plugin may send the following data to the AudioLinter service:

* your AudioLinter API key
* your site URL or domain for account and quota validation
* selected audio files for analysis or repair processing
* upload session metadata such as filename, mime type, and file size
* analysis task IDs, job status data, and result payloads

The plugin includes an explicit consent setting in the WordPress admin. Audio files are not sent for processing until a site administrator agrees to the Terms of Service and Privacy Policy and explicitly consents to external processing.

An AudioLinter account and valid API key are required for analysis and repair features.

== Installation ==

1. In WordPress, go to Plugins > Add New, search for "AudioLinter", and click Install Now.
2. Activate the plugin through the `Plugins` screen in WordPress.
3. Go to AudioLinter > Settings.
4. Enter your AudioLinter API key.
5. Review the external service information and enable the legal consent checkbox.
6. Choose the post types where the AudioLinter metabox should appear.
7. Open a supported post type, upload or select an audio file, and start an analysis.

== Frequently Asked Questions ==

= Does this plugin require a third-party service? =

Yes. AudioLinter connects to the external service at api.audiolinter.com for secure uploads, audio analysis, usage checks, and optional repair workflows.

= Does the plugin send audio files to external servers? =

Yes. Selected audio files are sent to AudioLinter servers for processing, but only after an administrator has explicitly accepted the consent checkbox in the plugin settings.

= Do I need an AudioLinter account? =

Yes. A valid AudioLinter account and API key are required to use the service-connected features.

= What does AudioLinter check? =

AudioLinter focuses on spoken-word audio quality checks such as integrated loudness, peak levels, and Dead Air detection.

= Can AudioLinter help with loudness normalization? =

Yes. The plugin reports loudness results and provides guidance for getting audio closer to the recommended target range.

= Can the plugin repair audio automatically? =

Audio repair actions are available only when the connected AudioLinter plan includes repair support.

= Does the plugin work without WordPress.com or Jetpack? =

Yes. AudioLinter does not require WordPress.com or Jetpack.

= Where can I review the service policies? =

Terms of Service: https://audiolinter.com/terms

Privacy Policy: https://audiolinter.com/datenschutz

== Screenshots ==

1. AudioLinter dashboard with recent analysis results and account-aware usage information.
2. Post editor metabox for uploading or selecting an audio file and starting analysis.
3. Analysis feedback showing loudness, peak, and Dead Air guidance.
4. Settings page with API credentials, consent checkbox, and editor configuration.
5. Help and support area for troubleshooting and workflow guidance.

== Credits ==

The admin screens use three typefaces, bundled with the plugin and served from your own site (no request to Google Fonts): Big Shoulders, Barlow and Caveat Brush, each under the SIL Open Font License 1.1. The licence texts are in `assets/fonts/`.

== Changelog ==

= 1.0.39 =

* New: after a fresh check or a repair, the loudness screen in the editor draws its notes like a pencil on the console: circles round the problem spots, then the notes are written in. Stored results and "reduce motion" settings show them right away.
* Fixed: a completely level recording showed no trace on the loudness screen.
* Fixed: cancelling an analysis that had resumed after reloading the editor reported "Analysis failed", and the next upload stopped straight away. It now says the analysis was cancelled, and the next one runs.
* Changed: the editor's analysis and repair code is split into smaller, tested parts. Nothing changes in how it works.

= 1.0.38 =

* New: in the block editor, AudioLinter has its own sidebar (toolbar icon and the "more" menu). A short panel in the Post tab points to it, and the sidebar opens once by itself after the update. A running analysis, a picked file or a fresh result stay put when you close and reopen it. The classic editor keeps the meta box.
* New: a redesigned settings screen. Connection first, with a masked key and a status lamp, then how checks work on this site (target, post types, auto-check, consent). Service URL, support URL, webhook token and diagnostics sit under "Advanced".
* Fixed: saving a post, including autosave, replaced the result in the editor panel with "Please save this post as a draft first" and left the panel empty afterwards. The result now stays.
* Fixed: a file at the right loudness but with peaks above the ceiling got no "Fix loudness" button in the editor, right under the advice to use it.
* Fixed: a true peak just over the ceiling, such as -0.998 dBTP, was shown rounded as "-1.0 dBTP" next to a failed check. It now shows enough decimals to read as over the ceiling.
* Changed: plan and quota are shown on the overview only, no longer repeated on the settings screen.

= 1.0.37 =

* New: the editor panel shows the episode's loudness over time, with handwritten notes where it gets too loud, too quiet or has a gap, each with its timecode.
* New: the AudioLinter overview shows every checked episode with its loudness history, and today's quota as a level meter.
* New: a redesigned look for all AudioLinter screens, dark or light to match your system. The typefaces ship with the plugin; nothing is loaded from Google Fonts.
* Fixed: a file at the right loudness but with peaks above the ceiling said "Your post is within the target range" under "Needs attention". It now names the peaks and the ceiling.
* Fixed: the overview judged every post against the Apple Podcasts numbers. Posts with a Spotify, YouTube or EBU target are now judged against their own target.
* Fixed: the help page now gives the peak ceiling in dBTP and recommends a true-peak limiter for peaks that are too high (it said "reduce limiting").
* Fixed: the plan card in the overview now updates after an analysis.
* Changed: upload limit, delivery mode and session lifetime moved from the overview to Settings.

= 1.0.36 =

* New: the settings screen now points at the free browser check on audiolinter.com, for files that are not in WordPress.

= 1.0.35 =

* New: choose which platform you publish to. AudioLinter now checks and repairs against Apple Podcasts (-16 LUFS), Spotify or YouTube (-14 LUFS), or EBU R128 broadcast (-23 LUFS), instead of always assuming -16.
* New: individual posts can use a different target than the rest of the site, for the episode that goes somewhere else.

= 1.0.34 =

* Fixed: clicking Repair on a post that has no analysis to repair now explains that you need to run the analysis first, instead of showing a technical validation error.
* Fixed: background status refreshes no longer overlap on slow connections, so a finished result can no longer briefly flicker back to "processing".
* Security: additional output escaping in the admin panel and sanitising of the repaired-file download name, as defence-in-depth. No change to how the plugin behaves for you.

= 1.0.33 =

* Fixed: a result you just produced is no longer relabelled "Previous result" a few seconds later while showing the very same numbers.

= 1.0.32 =

* New: cancel a running analysis or repair. If you picked the wrong episode you no longer have to wait it out — the job stops, and the unit it used is credited back to today's quota.
* Fixed: the automatic check that runs after a repair no longer counts against your analyses. One repair costs one repair, not two analyses on top.
* Fixed: analysing a file from the media library works on sites that are not publicly reachable — local, staging, intranet, or password-protected installs. The file is read in your browser instead of being fetched from the outside.
* Fixed: choosing a file no longer loses your selection a couple of seconds later, which made "Analyze" report an unsupported format for a file you had clearly selected.
* Fixed: a repaired file is no longer shown as a failure. When loudness is on target and only silence remains — which the repair deliberately never touches — the result says so instead of showing red.
* Fixed: a repair that could not be verified no longer leaves the post stuck on "re-analyzing" forever.
* Fixed: a long filename no longer stretches the AudioLinter panel out of the sidebar.
* Fixed: repaired WAV files are labelled as WAV instead of MP3, so downloads and the preview player behave.
* Fixed: files too short to measure are refused with an explanation, instead of being reported as extremely quiet and offered a repair. Loudness needs at least three seconds of audio.
* Fixed: unsupported formats are rejected when you pick them, not after a full upload.
* Fixed: a partly uploaded file is refused instead of being measured as if it were complete, so a dropped connection can no longer produce a confident but wrong reading.
* Security: results sent back to your site are now signed with a key derived from your API key rather than the key itself, so the key no longer travels through the job queue.

= 1.0.31 =

* New: you can now upgrade to Pro from the plan card in the dashboard and settings, instead of only when a limit is reached.
* Changed: repaired audio keeps the sample rate and format of the file you uploaded. A 44.1 kHz podcast comes back at 44.1 kHz, and a WAV master comes back as a WAV instead of a lossy MP3.
* Changed: the plugin author is now shown as SchweizerleLab, the business behind AudioLinter.
* Changed: the backend URL field is named and described for what it is — a setting almost nobody should touch.
* Fixed: security — saving a pending task now checks that you may edit that specific post, not just that you may upload files.

= 1.0.30 =

* Changed: AudioLinter is now distributed through the WordPress.org plugin directory — install and update it like any other plugin. Pro is a property of your API key, so upgrading never means reinstalling.
* New: first-run guidance — a Settings link in the plugins list, a dismissible setup notice, and a short setup panel that disappears once your key is saved.
* New: the webhook token can be regenerated from the settings screen.
* Fixed: security — the API key and webhook token are now masked instead of shown in plain text.
* Fixed: security — messages from the AudioLinter service are escaped before being displayed.
* Fixed: the upgrade button at the quota limit now works without any prior configuration.
* Fixed: dead air is drawn as silence in the insights chart instead of at normal level.
* Fixed: files with no measurable loudness are refused instead of being "repaired" into noise.

= 1.0.29 =

* Critical fix: a malformed function call in the webhook-URL validation could cause a fatal error on admin pages when a webhook URL was configured. Present since 1.0.27; update immediately if you use webhooks.
* Fixed: the dashboard's "Detailed Insights" button was incorrectly labeled "(Premium)" — the panel is available on every plan.

= 1.0.28 =

* New: Loudness Range (LRA) is now shown alongside LUFS, True Peak, and Dead Air in the editor panel, the dashboard, and the post list — informational only, it does not change the pass/fail status.

= 1.0.27 =

* New: "Add to Media Library" button on the repaired-file card — saves the corrected audio to your Media Library without inserting it into the post.
* Fixed: on sites with "Plain" permalinks, status polling, downloads and bulk status failed with "No route was found". All plugin requests now work with every permalink setting.
* Fixed: the Download and Insert buttons disappeared after reloading the editor; the repaired file is now remembered.
* Fixed: the result card could overflow the editor sidebar and get clipped on the right.
* Fixed: a temporary connection problem while loading usage stats caused an HTTP 500 instead of a clean error message.
* Improved: the external-processing consent in Settings shows a clear "Action required" badge until accepted.

= 1.0.26 =

* After repairing loudness in the editor panel, you can insert the corrected audio straight into your post with one click — it is added to your Media Library and inserted as an audio block at the cursor (block editor; other editors get a Media Library confirmation). Completes the fix-without-leaving-the-editor flow alongside the 1.0.25 download.

= 1.0.25 =

* You can now repair loudness and download the corrected audio directly from the post editor's AudioLinter panel, without opening the AudioLinter dashboard. A "Fix loudness" button appears under a flagged result, and a Download button appears once the repair finishes.
* Cleaner editor panel: redundant help text removed; your plan and remaining daily analyses and fixes now show as compact, colour-coded chips (green/orange/red) with a hover tooltip. On the Free plan, fixing shows a short upgrade prompt.

= 1.0.24 =

* Security: your AudioLinter API key and webhook token are no longer written into the post editor's page HTML, where any user allowed to edit posts (not just administrators) could read them. They were never used in the browser — every backend call already runs server-side.
* Security: the bulk status view now only returns quality-control results for posts you are allowed to edit, instead of any requested post ID.
* Hardening: every plugin file now refuses direct access, and the plugin loads its own translations from the bundled languages folder.

= 1.0.23 =

* Security: the "trigger fix" action now verifies you can edit the specific post before starting a cloud fix, so a fix (and its quota use) can no longer be triggered against a post you don't own. The background call that remembers an in-progress task across page reloads now requires a valid security nonce, closing a cross-site request forgery gap.
* The loudness chart libraries are now bundled with the plugin instead of being loaded from a CDN, and the upgrade button opens the hosted checkout page directly instead of an external overlay script. No third-party scripts are loaded anymore.

= 1.0.7 - 1.0.22 =

* Two-pass EBU R128 loudness normalization for more accurate repair targeting (-16 LUFS / -1 dBTP).
* Reworked, fully branded admin and editor UI (warm surfaces, accessible focus/hover/pressed states, responsive and reduced-motion aware).
* Redesigned insights dialog: two-column layout, seekable repaired-audio player, per-metric colouring, and a clearer loudness-over-time chart.
* Staged upload/analysis progress with phase labels instead of a bare spinner.
* Branded drag-and-drop file picker with graceful no-JavaScript fallback.
* Numerous reliability fixes for media-library imports, larger files, status labelling (loudness vs. dead air), and result-panel flicker.

= 1.0.6 =

* Added an explicit legal consent flow for external audio processing.
* Added stronger external service disclosure for WordPress.org submission readiness.
* Improved admin UX for service-connected analysis workflows.
* Continued refinement of usage, support, and settings experiences.

== Upgrade Notice ==

= 1.0.39 =

The loudness screen pencils its notes in after a check, and cancelling a resumed analysis no longer reports a failure.

= 1.0.38 =

The editor panel moves into its own AudioLinter sidebar in the block editor, and saving a post no longer clears the result.

= 1.0.37 =

Redesigned screens with the loudness history in the editor, plus fixes for the peak verdict and for per-post targets in the overview.

= 1.0.27 =

Important fix for sites with "Plain" permalinks (analysis/downloads failed there), plus a new "Add to Media Library" action and several editor polish fixes.

= 1.0.26 =

Insert the repaired audio directly into your post (Media Library + audio block) after a fix, right from the editor panel.

= 1.0.25 =

Repair loudness and download the fixed audio directly in the post editor, plus a cleaner panel with colour-coded usage chips.

= 1.0.24 =

Security update: stops the API key and webhook token from appearing in editor page HTML for post editors, and limits bulk status to posts you can edit. Updating is recommended.

= 1.0.23 =

Security update: closes an ownership-check gap in the fix action and adds CSRF protection to a background admin request. Updating is recommended.

= 1.0.6 =

This release adds the legal consent flow required before sending audio files to AudioLinter servers for processing.
