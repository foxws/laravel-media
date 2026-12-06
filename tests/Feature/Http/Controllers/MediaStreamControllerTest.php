<?php

declare(strict_types=1);

use Foxws\Media\Delivery\Marker;
use Foxws\Media\Delivery\PackageSegments;
use Foxws\Media\Delivery\Track;
use Foxws\Media\Encryption\EncryptionKey;
use Foxws\Media\Facades\Media;
use Foxws\Media\Facades\MediaStream;
use Foxws\Media\FFMpeg\ThumbnailsResult;
use Foxws\Media\Filesystem\Disk;
use Foxws\Media\Testing\FakeProbe;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    Storage::fake('videos');
    Storage::fake('segments');
    config(['media.delivery.cache_disk' => 'segments']);
    Media::fake(['video-1.mp4' => FakeProbe::video(duration: 13)]);
    Route::mediaStream('videos/{video}', 'videos');
});

it('serves the mpeg-ts master playlist with links to the media playlists', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"));

    $this->get('videos/1/hls.m3u8')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.apple.mpegurl')
        ->assertSee('http://localhost/videos/1/0/index.m3u8');
});

it('serves media playlists with links to the segments', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"));

    $this->get('videos/1/0/index.m3u8')
        ->assertOk()
        ->assertSee(['http://localhost/videos/1/0/0.ts', 'http://localhost/videos/1/0/2.ts'])
        ->assertDontSee('#EXT-X-KEY');
});

it('packages and serves segments', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"));

    $this->get('videos/1/0/1.ts')->assertOk()->assertHeader('Content-Type', 'video/mp2t');
    $this->get('videos/1/0/9.ts')->assertNotFound();
    $this->get('videos/1/3/index.m3u8')->assertNotFound();
});

it('lets only the viewer cache what it serves', function (string $uri) {
    Storage::disk('videos')->put('captions.vtt', "WEBVTT\n");
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4")->stream()
        ->withSubtitles('captions.vtt')
        ->withMarkers([new Marker(0, 5, 'Intro', 'chapter')]));

    $cacheControl = (string) $this->get("videos/1/{$uri}")->assertOk()->headers->get('Cache-Control');

    expect($cacheControl)->toContain('private')->not->toContain('public');
})->with(['0/0.ts', '0/video/init.mp4', '0/video/0.m4s', 'subtitles/0.vtt', 'subtitles/0/cmaf.vtt', 'chapters.vtt']);

it('answers conditional and range requests for segments', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"));

    $etag = $this->get('videos/1/0/1.ts')->assertOk()->assertHeader('Accept-Ranges', 'bytes')->headers->get('ETag');

    expect($etag)->toBeString();
    $this->get('videos/1/0/1.ts', ['If-None-Match' => $etag])->assertStatus(304);
    $this->get('videos/1/0/1.ts', ['Range' => 'bytes=0-3'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-3/10');
});

it('links and serves the keys of encrypted streams', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4")->stream()
        ->withEncryption(fn (int $period) => EncryptionKey::derive('secret', "video:{$video}:{$period}"), rotateEvery: 2));

    $this->get('videos/1/0/index.m3u8')
        ->assertSee(['#EXT-X-KEY:METHOD=AES-128,URI="http://localhost/videos/1/0/keys/0.key"', 'URI="http://localhost/videos/1/0/keys/1.key"'], escape: false);

    expect($this->get('videos/1/0/keys/1.key')->assertOk()->getContent())->toBe(EncryptionKey::derive('secret', 'video:1:1')->binary());
});

it('has no keys for unencrypted streams', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"));

    $this->get('videos/1/0/keys/0.key')->assertNotFound();
    $this->post('videos/1/license.json')->assertNotFound();
});

it('links the key and the clearkey license of encrypted cmaf and dash streams', function () {
    $key = EncryptionKey::derive('secret', 'video:1');
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4")->stream()->withEncryption($key))->signed();

    $master = (string) $this->get(URL::temporarySignedRoute('media.videos.cmaf', now()->addHour(), ['video' => 1]))->assertOk()->getContent();
    preg_match('#http://localhost/videos/1/0/video/index\.m3u8\?[^\s"]+#', $master, $playlistUrl);

    $this->get($playlistUrl[0])->assertSee('#EXT-X-KEY:METHOD=SAMPLE-AES-CTR,URI="http://localhost/videos/1/0/keys/0.key?expires=', escape: false);

    $manifest = simplexml_load_string((string) $this->get(MediaStream::dashUrl('videos', ['video' => 1]))->assertOk()->getContent());
    $licenseUrl = (string) $manifest->Period->AdaptationSet[0]->ContentProtection[1]->children('https://dashif.org/CPS')->Laurl;

    expect($licenseUrl)->toStartWith('http://localhost/videos/1/license.json?expires=');
    $this->postJson($licenseUrl, ['kids' => [], 'type' => 'temporary'])->assertOk()->assertExactJson(['keys' => [$key->toJsonWebKey()], 'type' => 'temporary']);
    $this->get($licenseUrl)->assertOk();
    $this->post('videos/1/license.json')->assertForbidden();
});

it('only serves signed streams with a valid signature and signs every url', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"))->signed();

    $this->get('videos/1/hls.m3u8')->assertForbidden();

    $master = $this->get(MediaStream::hlsUrl('videos', ['video' => 1]))->assertOk()->getContent();
    $playlistUrl = collect(explode("\n", (string) $master))->first(fn (string $line) => str_starts_with($line, 'http'));
    $playlist = $this->get($playlistUrl)->assertOk()->getContent();
    $segmentUrl = collect(explode("\n", (string) $playlist))->first(fn (string $line) => str_starts_with($line, 'http'));

    expect($segmentUrl)->toContain('signature=');
    $this->get($segmentUrl)->assertOk();
    $this->get(strtok($segmentUrl, '?'))->assertForbidden();
});

it('serves cmaf streams with track playlists, initialization segments and fragments', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"));

    $this->get('videos/1/cmaf.m3u8')
        ->assertSee('#EXT-X-VERSION:7')
        ->assertSee(['URI="http://localhost/videos/1/0/audio/index.m3u8"', 'http://localhost/videos/1/0/video/index.m3u8'], escape: false);

    $this->get('videos/1/0/video/index.m3u8')
        ->assertOk()
        ->assertSee(['#EXT-X-MAP:URI="http://localhost/videos/1/0/video/init.mp4"', 'http://localhost/videos/1/0/video/2.m4s'], escape: false);

    $this->get('videos/1/0/audio/1.m4s')->assertOk()->assertHeader('Content-Type', 'audio/mp4');
    $this->get('videos/1/0/video/init.mp4')->assertOk()->assertHeader('Content-Type', 'video/mp4');
    $this->get('videos/1/0/subtitles/init.mp4')->assertNotFound();
});

it('serves the i-frames track of cmaf streams with trick play', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4")->stream()->withTrickPlay());

    $this->get('videos/1/cmaf.m3u8')->assertSee('URI="http://localhost/videos/1/0/iframes/index.m3u8"', escape: false);
    $this->get('videos/1/0/iframes/index.m3u8')->assertOk()->assertSee(['#EXT-X-I-FRAMES-ONLY', 'http://localhost/videos/1/0/iframes/2.m4s']);
    $this->get('videos/1/0/iframes/1.m4s')->assertOk()->assertHeader('Content-Type', 'video/mp4');
    $this->get('videos/1/dash.mpd')->assertSee('http://localhost/videos/1/0/iframes/init.mp4');
});

it('serves every audio stream as a track of its own', function () {
    Media::fake(['video-1.mp4' => FakeProbe::video(duration: 13, audioLanguages: ['eng', 'jpn'])]);
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"));

    $this->get('videos/1/cmaf.m3u8')->assertSee('URI="http://localhost/videos/1/0/audio-1/index.m3u8"', escape: false);
    $this->get('videos/1/0/audio-1/index.m3u8')->assertOk()->assertSee(['http://localhost/videos/1/0/audio-1/init.mp4', 'http://localhost/videos/1/0/audio-1/2.m4s']);
    $this->get('videos/1/0/audio-1/1.m4s')->assertOk()->assertHeader('Content-Type', 'audio/mp4');
    $this->get('videos/1/0/audio-1/init.mp4')->assertOk();
    $this->get('videos/1/0/audio-2/init.mp4')->assertNotFound();
    $this->get('videos/1/0/video-1/init.mp4')->assertNotFound();
});

it('serves a dash manifest with signed segment urls', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"))->signed();

    $response = $this->get(MediaStream::dashUrl('videos', ['video' => 1]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/dash+xml');

    $manifest = simplexml_load_string((string) $response->getContent());
    $segmentUrl = (string) $manifest->Period->AdaptationSet[0]->Representation->SegmentList->SegmentURL[1]['media'];
    $initUrl = (string) $manifest->Period->AdaptationSet[1]->Representation->SegmentList->Initialization['sourceURL'];

    expect($segmentUrl)->toStartWith('http://localhost/videos/1/0/video/1.m4s?expires=');
    $this->get($segmentUrl)->assertOk();
    $this->get($initUrl)->assertOk()->assertHeader('Content-Type', 'audio/mp4');
});

it('picks the segment format by route, whatever the resolver set', function () {
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4")->stream()->fragmented());

    $this->get('videos/1/hls.m3u8')->assertSee(['#EXT-X-VERSION:3', 'http://localhost/videos/1/0/index.m3u8']);
    $this->get('videos/1/0/index.m3u8')->assertSee('http://localhost/videos/1/0/0.ts');
});

it('serves subtitles for cmaf, mpeg-ts and dash', function () {
    Storage::disk('videos')->put('captions/en.vtt', "WEBVTT\n\n00:00.000 --> 00:01.000\nHello");
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4")->stream()->withSubtitles('captions/en.vtt', 'en', 'English'));

    $this->get('videos/1/cmaf.m3u8')->assertSee('URI="http://localhost/videos/1/subtitles/0/cmaf.m3u8"', escape: false);
    $this->get('videos/1/hls.m3u8')->assertSee('URI="http://localhost/videos/1/subtitles/0/hls.m3u8"', escape: false);
    $this->get('videos/1/subtitles/0/cmaf.m3u8')->assertSee('http://localhost/videos/1/subtitles/0/cmaf.vtt');
    $this->get('videos/1/dash.mpd')->assertSee('<BaseURL>http://localhost/videos/1/subtitles/0.vtt</BaseURL>', escape: false);

    $this->get('videos/1/subtitles/0/cmaf.vtt')->assertSee('X-TIMESTAMP-MAP=MPEGTS:900000');
    $this->get('videos/1/subtitles/0/hls.vtt')->assertSee('X-TIMESTAMP-MAP=MPEGTS:0,');
    $this->get('videos/1/subtitles/0.vtt')->assertDontSee('X-TIMESTAMP-MAP');
    $this->get('videos/1/subtitles/1.vtt')->assertNotFound();
});

it('serves thumbnails as an image track in hls and dash', function () {
    Storage::fake('storyboards')->put('1/sb_001.webp', 'sheet');
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4")->stream()
        ->withThumbnails(new ThumbnailsResult(Disk::make('storyboards'), ['1/sb_001.webp'], '1/sb.vtt', 2.0, 4, 2, 2)));

    $this->get('videos/1/cmaf.m3u8')->assertSee('CODECS="webp",URI="http://localhost/videos/1/thumbnails.m3u8"', escape: false);
    $this->get('videos/1/hls.m3u8')->assertSee('#EXT-X-IMAGE-STREAM-INF');
    $this->get('videos/1/thumbnails.m3u8')->assertSee('http://localhost/videos/1/thumbnails/0.webp');
    $this->get('videos/1/dash.mpd')->assertSee('<SegmentURL media="http://localhost/videos/1/thumbnails/0.webp"/>', escape: false);
    $this->get('videos/1/thumbnails/0.webp')->assertOk()->assertHeader('Content-Type', 'image/webp');
    $this->get('videos/1/thumbnails/1.webp')->assertNotFound();
});

it('serves the chapters as webvtt', function () {
    Media::fake(['video-1.mp4' => [...FakeProbe::video(duration: 13), 'chapters' => [['start_time' => '0', 'end_time' => '6', 'tags' => ['title' => 'Opening']]]]]);
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4")->stream()->withChapters());

    $this->get('videos/1/chapters.vtt')->assertOk()->assertHeader('Content-Type', 'text/vtt; charset=utf-8')->assertSee("00:00:00.000 --> 00:00:06.000\nOpening", escape: false);

    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"));

    $this->get('videos/1/chapters.vtt')->assertNotFound();
});

it('queues the first segments of a track and the next ones after each fragment', function () {
    Bus::fake();
    config([
        'filesystems.disks.videos' => ['driver' => 'local', 'root' => sys_get_temp_dir()],
        'filesystems.disks.segments' => ['driver' => 'local', 'root' => sys_get_temp_dir()],
        'queue.default' => 'database',
        'media.delivery.look_ahead' => 2,
        'media.delivery.look_ahead_via' => 'queue',
    ]);
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"));

    $this->get('videos/1/0/video/index.m3u8')->assertOk();
    $this->get('videos/1/0/video/1.m4s')->assertOk();
    $this->get('videos/1/dash.mpd')->assertOk();

    Bus::assertDispatched(PackageSegments::class, fn (PackageSegments $job) => $job->segments === [0] && $job->track === Track::Video);
    Bus::assertDispatched(PackageSegments::class, fn (PackageSegments $job) => $job->segments === [1] && $job->track === Track::Video);
    Bus::assertDispatched(PackageSegments::class, fn (PackageSegments $job) => $job->segments === [2] && $job->track === Track::Video);
    Bus::assertDispatched(PackageSegments::class, fn (PackageSegments $job) => $job->track === Track::Audio);
});

it('keeps the urls in signed playlists valid as long as the link they came from', function () {
    $this->freezeTime();
    MediaStream::define('videos', fn (string $video) => Media::fromDisk('videos')->open("video-{$video}.mp4"))->signed(600);

    $longLink = MediaStream::hlsUrl('videos', ['video' => 1], now()->addHours(6));
    $shortLink = MediaStream::hlsUrl('videos', ['video' => 1], 30);

    $this->get($longLink)->assertOk()->assertSee('index.m3u8?expires='.now()->addHours(6)->getTimestamp(), escape: false);
    $this->get($shortLink)->assertOk()->assertSee('index.m3u8?expires='.now()->addMinutes(10)->getTimestamp(), escape: false);
});
