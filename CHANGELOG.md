# Changelog

All notable changes to `laravel-media` will be documented in this file.

## 1.0.1 - 2026-12-24

- `DirectStream` is split into traits. This only moves code; the public API and behaviour stay the same.

<!-- Release notes generated using configuration in .github/release.yml at 0a7bf2c37f5d82ec448954fa4475f5803c3490c5 -->
### What's Changed

#### Other Changes

* Split DirectStream into traits by @francoism90 in https://github.com/foxws/laravel-media/pull/92
* Bump stefanzweifel/changelog-updater-action from 1.13.3 to 1.13.4 by @dependabot\[bot\] in https://github.com/foxws/laravel-media/pull/91
* Bump stefanzweifel/git-auto-commit-action from 7.2.1 to 7.3.1 by @dependabot\[bot\] in https://github.com/foxws/laravel-media/pull/90

**Full Changelog**: https://github.com/foxws/laravel-media/compare/1.0.0...1.0.1

## 1.0.0 - 2026-12-12

This is the first stable release. It contains the same code as [0.10.0](https://github.com/foxws/laravel-media/releases/tag/0.10.0). From here on, breaking changes only come in major versions, so apps and packages can require `^1.0`.

<!-- Release notes generated using configuration in .github/release.yml at 51ba3d63c7194feb553b4a8453098f01f9241f03 -->
**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.10.0...1.0.0

## 0.10.0 - 2026-12-12

This release adds a typed pixel format to formats, fixes 10-bit pixel formats breaking NVENC encodes, and checks image qualities before ffmpeg runs.

New:

- `Format::pixelFormat()` sets the pixel format of the encoded video, with the `PixelFormat` enum or any ffmpeg name, for example `Format::hevc()->pixelFormat(PixelFormat::Yuv420p10le)` or `'yuv444p'`. It replaces the preset's pixel format instead of passing a second `-pix_fmt`.

Fixed:

- `Format::forHardware()` removed only the first `-pix_fmt`. A pixel format passed to `withArguments()` stayed and came after the `yuv420p` NVENC needs, so an H.264 encode on NVENC with a 10-bit pixel format failed. Every pixel format is now replaced: NVENC gets `yuv420p`, and VAAPI and Quick Sync get none.
- `Format::jpeg()`, `Format::webp()` and `thumbnails()->format()` passed any quality to ffmpeg, so a WebP-style `75` for a `jpg` sheet silently became about the worst JPEG quality. A quality outside 1-31 for JPEG or 0-100 for WebP now throws `InvalidFormatException`.
- A format `withoutVideo()`, such as `Format::h264()->withoutVideo()`, no longer passes `-pix_fmt`.

<!-- Release notes generated using configuration in .github/release.yml at e36c8457b8da82cc9108f84b3042d0a145dd3a00 -->
### What's Changed

#### Other Changes

* Add a typed pixel format to Format and check image qualities by @francoism90 in https://github.com/foxws/laravel-media/pull/89

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.9.1...0.10.0

## 0.9.1 - 2026-12-06

This release fixes segments of direct streams failing to package when several workers start on the same track at once.

Fixed:

- Look-ahead jobs that packaged the first segments of a track at the same time could fail with `ExportFailedException` ("Unable to create a directory at …/video. mkdir(): File exists"). A recursive `mkdir()` gives up when another worker creates one of the parent directories first, before the directory itself exists. Exports to local disks now try again, and each attempt gets further down the tree.

### What's Changed

* Retry creating local directories when another worker creates part of them by @francoism90 in https://github.com/foxws/laravel-media/pull/88

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.9.0...0.9.1

## 0.9.0 - 2026-12-06

This release adds animated previews, a blurred-background fit for reels, and an expiry per link for signed streams.

New:

- `$opener->preview()` joins short moments of a video into a small, silent, looping animated WebP, or a GIF with `Format::gif()`, for example to play when someone hovers over a thumbnail. By default it takes 6 evenly spaced 1-second moments at 480 wide and 12 fps. You can also pass a list of `Clip` or `Scene` instead. It returns the usual ffmpeg builder, so `toDisk()`, `onProgress()` and `timeout()` work as usual.
- `Format::webp()` and `Format::gif()` write looping animations without audio.
- `Scale::fitOnBlur($width, $height, zoom:, brightness:)` puts the picture on a blurred, darkened copy of itself instead of black bars, for example a landscape video in a vertical reel. The zoom goes from showing the whole picture (0) to filling the frame (100). It needs no probe, so it works for clips of different sizes.
- `MediaStream::url()`, `hlsUrl()`, `dashUrl()` and `chaptersUrl()` take an optional expiry for signed streams: a date, a `DateInterval` or seconds. The URLs inside the playlists stay valid until that link expires or for the stream's lifetime, whichever is later, so a long link keeps the whole session playable.

Fixed:

- `clips()` with a format `withoutAudio()` failed in ffmpeg ("Automatic encoder selection failed") when the files had audio. The reel is now silent instead.

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Let stream URLs expire per link by @francoism90 in https://github.com/foxws/laravel-media/pull/85
* Add Scale::fitOnBlur() for pictures on a blurred background by @francoism90 in https://github.com/foxws/laravel-media/pull/86
* Add animated WebP and GIF previews by @francoism90 in https://github.com/foxws/laravel-media/pull/87

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.8.0...0.9.0

## 0.8.0 - 2026-12-04

This release keeps keyframe indexing within PHP's memory limit for long videos, and adds a `threads` setting for ffmpeg encodes.

Fixed:

- Indexing a long MP4 for a direct stream could run out of memory. The reader built a PHP array for every entry of the sample tables, about 480 bytes each, so a video with around 1M frames and B-frames (roughly 4–5 hours at 60 fps) used up a 512M limit on its own. An Octane worker indexing it on first play crashed on every request, because the index was never saved. The tables are now read in chunks into one list of times, so the 2M samples the reader accepts fit in well under 128 MB. The keyframes it finds are unchanged.

New:

- `MEDIA_THREADS` (`media.threads`) sets `-threads` on every encode: exports, extra outputs, `ladder()`, renditions encoded on request and thumbnails. `0` lets every encoder pick its own number, and a positive number caps it, for example so queue workers leave cores free for the web server. It's empty by default, which leaves the choice to ffmpeg as before. Invalid values throw an `InvalidFormatException`.

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Read MP4 sample tables in chunks to keep keyframe indexing within memory by @francoism90 in https://github.com/foxws/laravel-media/pull/82
* Add a threads setting for ffmpeg encodes by @francoism90 in https://github.com/foxws/laravel-media/pull/83
* Ask readers to consider supporting Laravel FFmpeg and nginx-vod-module by @francoism90 in https://github.com/foxws/laravel-media/pull/84

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.7.1...0.8.0

## 0.7.1 - 2026-11-26

This release fixes the idle timeout from 0.7.0 for thumbnail sheets.

ffmpeg writes no progress until its first output, and a sheet is only written once it's full. On long or high-resolution video that can take minutes, so with `MEDIA_IDLE_TIMEOUT` set, 0.7.0 could stop a healthy `thumbnails()` run. Sheets now ignore the configured idle timeout, and only use one set with `thumbnails()->idleTimeout()`. Exports and ladders keep using it, and the new `withoutIdleTimeout()` turns it off for one export.

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Keep thumbnail sheets off the configured idle timeout by @francoism90 in https://github.com/foxws/laravel-media/pull/81

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.7.0...0.7.1

## 0.7.0 - 2026-11-26

This release adds `media:doctor`, an idle timeout, checks of what ffmpeg was built with, and two-pass loudness normalization.

Some changes affect existing apps:

- `media:info` is replaced by `media:doctor`. It still lists the executables with their paths and versions. It also checks that ffmpeg and ffprobe start and that the temporary files root is usable, and exits with an error when a check fails. Pass `--encoder`, `--muxer`, `--hwaccel` and similar options to require what your app needs, or `--json` for scripts.
- `Loudnorm` resamples to 48 kHz afterwards. Its dynamic mode works at 192 kHz, which made AAC output 96 kHz and PCM output 192 kHz. Pass `sampleRate: null` to keep the old behavior.
- An ffmpeg that can't start, for example because a shared library is missing, fails with the new `FailureReason::BrokenExecutable`, which isn't retryable, instead of `MissingInput`.

New:

- `MEDIA_IDLE_TIMEOUT` and `idleTimeout()` stop an ffmpeg export, thumbnail sheet or ladder that writes no progress, such as a stalled S3 or HTTP read. It fails with a retryable `Timeout` instead of hanging until `media.timeout`. It's off by default.
- `Media::capabilities()` lists what ffmpeg was built with, and has `has()`, `missing()` and `require()`. Use `Media::fake()->withCapabilities()` in tests.
- `$media->loudness()` measures an audio stream, and `new Loudnorm()->withMeasurement($measurement)` normalizes it in a second pass. That's more accurate, and keeps the dynamics when the measurement allows linear mode.

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Recognise an ffmpeg that can't start as a broken executable by @francoism90 in https://github.com/foxws/laravel-media/pull/77
* Stop ffmpeg when it writes no progress for the idle timeout by @francoism90 in https://github.com/foxws/laravel-media/pull/78
* Add two-pass loudness normalization by @francoism90 in https://github.com/foxws/laravel-media/pull/80
* Add media:doctor and check what ffmpeg was built with by @francoism90 in https://github.com/foxws/laravel-media/pull/79

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.6.1...0.7.0

## 0.6.1 - 2026-11-23

This release fixes several security issues. Upgrade if you process media from users or other untrusted sources.

Some fixes change behavior:

- Inputs only open with the demuxers in the new `media.inputs.format_whitelist`. HLS, DASH, concat and other formats that open more files or URLs are refused. Add their format to the list to open playlists or manifests you wrote yourself.
- Dynamic manifests only resolve URIs inside the manifest's directory. Call `within()` with the stream's directory when manifests are nested.
- Segments, subtitles and chapters are sent with `Cache-Control: private`, so shared caches and CDNs no longer store them.
- Encrypted segments get new IVs and are encrypted again on their next request. Export packages again that shared a key with other content.
- Process results, logs, events and exceptions have URL credentials and queries redacted. Use `$media->inputPath()` when you need a signed URL.
- `MediaFile::video()` refuses still images, a maximum fails when the duration or size is unknown, and the limits apply to every stream.

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Fix the changelog workflow on PHP 8.6 by @francoism90 in https://github.com/foxws/laravel-media/pull/68
* Fix pruning, unique look-ahead jobs and cleanup by @francoism90 in https://github.com/foxws/laravel-media/pull/76
* Fail closed in the MediaFile rule by @francoism90 in https://github.com/foxws/laravel-media/pull/75
* Redact URL secrets and more sensitive options by @francoism90 in https://github.com/foxws/laravel-media/pull/74
* Escape playlist values and harden stream delivery by @francoism90 in https://github.com/foxws/laravel-media/pull/73
* Derive segment IVs from their content and keep key files private by @francoism90 in https://github.com/foxws/laravel-media/pull/72
* Cap what is read and listed from media headers by @francoism90 in https://github.com/foxws/laravel-media/pull/71
* Keep paths inside their directory by @francoism90 in https://github.com/foxws/laravel-media/pull/70
* Limit the formats and protocols inputs are read with by @francoism90 in https://github.com/foxws/laravel-media/pull/69

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.6.0...0.6.1

## 0.6.0 - 2026-11-19

This release requires PHP 8.5 or newer. PHP 8.4 is no longer supported, and PHP 8.6 is now tested in CI. Stay on the previous version if you still run PHP 8.4.

<!-- Release notes generated using configuration in .github/release.yml at ec7fa2e8fe70dba2fb5e60524cfed61f1afe5939 -->
### What's Changed

#### Other Changes

* Drop PHP 8.4 and add PHP 8.6 by @francoism90 in https://github.com/foxws/laravel-media/pull/66

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.5.0...0.6.0

## 0.5.0 - 2026-11-12

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Bump stefanzweifel/git-auto-commit-action from 7.2.0 to 7.2.1 by @dependabot\[bot\] in https://github.com/foxws/laravel-media/pull/64
* Serve direct stream segments with fewer lookups, encrypt them once and stop waiting on slow encodes by @francoism90 in https://github.com/foxws/laravel-media/pull/65

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.4.2...0.5.0

## 0.4.2 - 2026-10-26

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Read MP4 keyframes from the sample tables and convert embedded subtitles in one run by @francoism90 in https://github.com/foxws/laravel-media/pull/63

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.4.1...0.4.2

## 0.4.1 - 2026-10-26

<!-- Release notes generated using configuration in .github/release.yml at main -->
**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.4.0...0.4.1

## 0.4.0 - 2026-10-26

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Keep probes and keyframe indexes in a database store and warm streams ahead of playback by @francoism90 in https://github.com/foxws/laravel-media/pull/62

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.3.9...0.4.0

## 0.3.9 - 2026-10-25

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Bump shivammathur/setup-php from 2.37.2 to 2.40.0 by @dependabot\[bot\] in https://github.com/foxws/laravel-media/pull/60
* Add a UHD ladder with 2160p and 1440p by @francoism90 in https://github.com/foxws/laravel-media/pull/61

### New Contributors

* @dependabot\[bot\] made their first contribution in https://github.com/foxws/laravel-media/pull/60

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.3.8...0.3.9

## 0.3.8 - 2026-10-14

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Add Laravel Boost tip to README and docs by @francoism90 in https://github.com/foxws/laravel-media/pull/59

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.3.7...0.3.8

## 0.3.7 - 2026-10-07

<!-- Release notes generated using configuration in .github/release.yml at 1b4ac5af69dfc94586514b5d0425ac0937e578fe -->
### What's Changed

#### Other Changes

* Trust a CA file or skip TLS verification for remote inputs by @francoism90 in https://github.com/foxws/laravel-media/pull/58

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.3.6...0.3.7

## 0.3.6 - 2026-10-07

<!-- Release notes generated using configuration in .github/release.yml at ea1fec99988bd3c04d1a07c1e38a794f437d99c4 -->
### What's Changed

#### Other Changes

* Encode ffmpeg builder output on the GPU with hardware() by @francoism90 in https://github.com/foxws/laravel-media/pull/57

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.3.5...0.3.6

## 0.3.5 - 2026-10-07

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Encrypt AV1 in fragmented MP4 per tile by @francoism90 in https://github.com/foxws/laravel-media/pull/56

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.3.4...0.3.5

## 0.3.4 - 2026-10-06

<!-- Release notes generated using configuration in .github/release.yml at 44acfd7787eab5a6a1b69a4388f31df1c79578d2 -->
### What's Changed

#### Other Changes

* Fake the error output and exit code of add-on executables by @francoism90 in https://github.com/foxws/laravel-media/pull/53
* Link the README to the documentation on foxws.nl by @francoism90 in https://github.com/foxws/laravel-media/pull/54
* Make Number public with a number of decimals by @francoism90 in https://github.com/foxws/laravel-media/pull/55

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.3.3...0.3.4

## 0.3.3 - 2026-10-06

<!-- Release notes generated using configuration in .github/release.yml at 17d697dabfd366f9f62e374149f4a07e26fde404 -->
### What's Changed

#### Other Changes

* Stream error output and skip warnings per run by @francoism90 in https://github.com/foxws/laravel-media/pull/52

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.3.2...0.3.3

## 0.3.2 - 2026-10-06

<!-- Release notes generated using configuration in .github/release.yml at 611ccc1504ac3224e8f215b0e3eb4f01a8d443dd -->
### What's Changed

#### Other Changes

* Decode on the CPU when the GPU can't decode the source by @francoism90 in https://github.com/foxws/laravel-media/pull/51

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.3.1...0.3.2

## 0.3.1 - 2026-10-05

<!-- Release notes generated using configuration in .github/release.yml at 0319eca463f61e27745fc62d2e1b85424ebcbae7 -->
### What's Changed

#### Other Changes

* Fall back to the CPU when the GPU can't be opened by @francoism90 in https://github.com/foxws/laravel-media/pull/50

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.3.0...0.3.1

## 0.3.0 - 2026-10-05

<!-- Release notes generated using configuration in .github/release.yml at 897e49f5b08b53d0ee5915c02681afb98a0151b3 -->
### What's Changed

#### Other Changes

* Encode renditions of direct streams on request by @francoism90 in https://github.com/foxws/laravel-media/pull/49

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.2.0...0.3.0

## 0.2.0 - 2026-10-05

<!-- Release notes generated using configuration in .github/release.yml at 3672f8b8cb61cdafa8e4ca784774e99646a74261 -->
### What's Changed

#### Other Changes

* Align ladder keyframes to the source by @francoism90 in https://github.com/foxws/laravel-media/pull/46
* Check and repair what browsers can play by @francoism90 in https://github.com/foxws/laravel-media/pull/47
* Make video playable on the GPU by @francoism90 in https://github.com/foxws/laravel-media/pull/48

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.1.2...0.2.0

## 0.1.2 - 2026-10-05

<!-- Release notes generated using configuration in .github/release.yml at main -->
### What's Changed

#### Other Changes

* Encrypt samples whose ciphertext is the string zero by @francoism90 in https://github.com/foxws/laravel-media/pull/45

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.1.1...0.1.2

## 0.1.1 - 2026-10-05

<!-- Release notes generated using configuration in .github/release.yml at 2e9004fcb3abe65c6a3ace2df3f6953c572a5dcb -->
### What's Changed

#### Other Changes

* Fit the thumbnail grid to a single sheet's thumbnails by @francoism90 in https://github.com/foxws/laravel-media/pull/44

**Full Changelog**: https://github.com/foxws/laravel-media/compare/0.1.0...0.1.1

## 0.1.0 - 2026-10-05

<!-- Release notes generated using configuration in .github/release.yml at cdf916008b40d36a1a91ed526d3b0775a78b347d -->
### What's Changed

#### Other Changes

* Add command inspection and save callbacks by @francoism90 in https://github.com/foxws/laravel-media/pull/1
* Upload results to S3 concurrently by @francoism90 in https://github.com/foxws/laravel-media/pull/2
* Add bitrate, two-pass and stream options to formats by @francoism90 in https://github.com/foxws/laravel-media/pull/3
* Add video and audio filters with watermark overlays by @francoism90 in https://github.com/foxws/laravel-media/pull/4
* Write several outputs from one ffmpeg run by @francoism90 in https://github.com/foxws/laravel-media/pull/5
* Generate thumbnail sprite sheets with a WebVTT file by @francoism90 in https://github.com/foxws/laravel-media/pull/6
* Detect scenes and join clips or files into reels by @francoism90 in https://github.com/foxws/laravel-media/pull/7
* Resolve configured executable paths and run the tests on Windows by @francoism90 in https://github.com/foxws/laravel-media/pull/8
* Accept any configured file as executable on Windows by @francoism90 in https://github.com/foxws/laravel-media/pull/9
* Report progress while ffmpeg runs by @francoism90 in https://github.com/foxws/laravel-media/pull/10
* Tone map HDR video to SDR by @francoism90 in https://github.com/foxws/laravel-media/pull/11
* Add Media::fake() for testing apps without ffmpeg by @francoism90 in https://github.com/foxws/laravel-media/pull/12
* Classify failures, report their context and add per-call timeouts by @francoism90 in https://github.com/foxws/laravel-media/pull/13
* Clean up after queue jobs and stop ffmpeg before a worker is killed by @francoism90 in https://github.com/foxws/laravel-media/pull/15
* Dispatch export and progress events, and cancel from progress callbacks by @francoism90 in https://github.com/foxws/laravel-media/pull/16
* Add a MediaFile validation rule and a Media section to php artisan about by @francoism90 in https://github.com/foxws/laravel-media/pull/17
* Package encoded media into HLS and DASH with Shaka Packager by @francoism90 in https://github.com/foxws/laravel-media/pull/18
* Encrypt packaged segments with AES keys by @francoism90 in https://github.com/foxws/laravel-media/pull/19
* Add typed Shaka Packager options for DRM, live DASH and base URLs by @francoism90 in https://github.com/foxws/laravel-media/pull/20
* Serve HLS and DASH manifests with signed URLs per request by @francoism90 in https://github.com/foxws/laravel-media/pull/21
* Index keyframes and plan copyable segments by @francoism90 in https://github.com/foxws/laravel-media/pull/22
* Stream HLS straight from stored files, packaging segments on request by @francoism90 in https://github.com/foxws/laravel-media/pull/23
* Encrypt direct HLS segments per request with AES-128 by @francoism90 in https://github.com/foxws/laravel-media/pull/24
* Serve direct HLS through Route::mediaStream() and prune the segment cache by @francoism90 in https://github.com/foxws/laravel-media/pull/25
* Stream fragmented MP4 and DASH straight from stored files by @francoism90 in https://github.com/foxws/laravel-media/pull/26
* Offer WebVTT subtitles in direct HLS and DASH streams by @francoism90 in https://github.com/foxws/laravel-media/pull/27
* Offer thumbnail sprite sheets as image tracks in direct streams by @francoism90 in https://github.com/foxws/laravel-media/pull/28
* Offer chapters, scenes and markers in direct HLS and DASH streams by @francoism90 in https://github.com/foxws/laravel-media/pull/29
* Remember probes per file version for direct streams by @francoism90 in https://github.com/foxws/laravel-media/pull/30
* Package direct stream segments ahead of their requests by @francoism90 in https://github.com/foxws/laravel-media/pull/31
* Write a track's initialization segment once by @francoism90 in https://github.com/foxws/laravel-media/pull/32
* Sample thumbnails from keyframes only by @francoism90 in https://github.com/foxws/laravel-media/pull/33
* Encrypt CMAF and DASH direct streams with ClearKey by @francoism90 in https://github.com/foxws/laravel-media/pull/35
* Let add-on packages bring their own executables and macros by @francoism90 in https://github.com/foxws/laravel-media/pull/36
* Add a native packager that needs only ffmpeg by @francoism90 in https://github.com/foxws/laravel-media/pull/37
* Remove the Shaka Packager driver by @francoism90 in https://github.com/foxws/laravel-media/pull/38
* Encode rendition ladders in one ffmpeg run by @francoism90 in https://github.com/foxws/laravel-media/pull/39
* Serve direct stream chapters as WebVTT by @francoism90 in https://github.com/foxws/laravel-media/pull/40
* Add trick play with I-frame playlists by @francoism90 in https://github.com/foxws/laravel-media/pull/41
* Offer every audio stream as a track to pick by language by @francoism90 in https://github.com/foxws/laravel-media/pull/42
* Document the package by @francoism90 in https://github.com/foxws/laravel-media/pull/43

### New Contributors

* @francoism90 made their first contribution in https://github.com/foxws/laravel-media/pull/1

**Full Changelog**: https://github.com/foxws/laravel-media/commits/0.1.0
