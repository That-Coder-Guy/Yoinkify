<?php
declare(strict_types=1);

try
{
    // Set custom temp directory for subprocesses
    putenv('TMPDIR=<TEMPORARY_DIRECTORY>');

    // Enable error logging
    ini_set('log_errors', 'On');
    ini_set('error_log', './log.txt');

    // Path to YouTube downloader binary
    $youtube_downloader_path = "./yt-dlp";

    // Ensure yt-dlp binary exists
    assert_true(file_exists($youtube_downloader_path), "YouTube downloader binary file missing.");

    // Get Spotify track ID from query params
    $spotify_track_id = $_GET['trackId'] ?? null;
    assert_true($spotify_track_id !== null, "Missing 'trackId' parameter.");

    // Validate requested output format
    $allowed_formats = ['mp3', 'wav', 'flac'];
    $output_format = strtolower($_GET['format'] ?? 'wav');
    assert_true(in_array($output_format, $allowed_formats), "Invalid 'format'. Allowed: " . implode(', ', $allowed_formats));

    // Request Spotify API token
    $spotify_token = get_spotify_access_token("SPOTIFY_CLIENT_ID",
                                            "SPOTIFY_CLIENT_SECRET");

    // Fetch ISRC from Spotify track
    $isrc = get_spotify_isrc($spotify_track_id, $spotify_token);

    // Search YouTube for ISRC
    $youtube_link = search_youtube_by_isrc($isrc, "YOUTUBE_API_KEY");

    // Stream audio from YouTube to ffmpeg to browser
    send_youtube_audio_as_file($youtube_link, $output_format, $isrc);
}
catch (Throwable $exc)
{
    // Catch unexpected PHP errors
    respond_error("PHP Exception", $exc->getMessage());
}
 
/**
 * Assert condition or return HTTP 400 error
 */
function assert_true(bool $condition, string $error_message) : void
{
    if (!$condition) {
        http_response_code(400);
        echo json_encode(["error" => $error_message]);
        exit;
    }
}

/**
 * Perform API request with error handling
 */
function make_api_request(string $url, string $method = 'GET', array $headers = [], $post_data = null)
{
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if (!empty($headers)) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($method === 'POST' && $post_data !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($post_data) ? http_build_query($post_data) : $post_data);
    }
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    assert_true(empty($curl_error), "CURL Error for $url: $curl_error");
    assert_true($http_code >= 200 && $http_code < 300, "API Error for $url (HTTP $http_code): $response");

    return json_decode($response, true);
}

/**
 * Get Spotify API access token
 */
function get_spotify_access_token(string $client_id, string $client_secret) : string
{
    $url = 'https://accounts.spotify.com/api/token';
    $headers = [
        'Authorization: Basic ' . base64_encode("$client_id:$client_secret"),
        'Content-Type: application/x-www-form-urlencoded'
    ];
    $post_data = ['grant_type' => 'client_credentials'];
    $response = make_api_request($url, 'POST', $headers, $post_data);
    assert_true($response && isset($response['access_token']), "Spotify authorization failed.");
    return $response['access_token'];
}

/**
 * Fetch ISRC code for a given Spotify track
 */
function get_spotify_isrc(string $track_id, string $access_token) : string
{
    $url = "https://api.spotify.com/v1/tracks/" . urlencode($track_id);
    $headers = ["Authorization: Bearer $access_token"];
    $response = make_api_request($url, 'GET', $headers);
    assert_true(!empty($response) && isset($response['external_ids']['isrc']), "Unable to obtain ISRC from Spotify.");
    return $response['external_ids']['isrc'];
}

/**
 * Search YouTube for a video by ISRC code
 */
function search_youtube_by_isrc(string $isrc, string $api_key) : string
{
    $searchQuery = urlencode($isrc);
    $url = "https://www.googleapis.com/youtube/v3/search?part=id&q={$searchQuery}&type=video&maxResults=1&key={$api_key}";
    $response = make_api_request($url);
    assert_true(isset($response['items'][0]['id']['videoId']), "ISRC code not found on YouTube");
    return "https://www.youtube.com/watch?v=" . $response['items'][0]['id']['videoId'];
}

/**
 * Stream audio from YouTube via yt-dlp + ffmpeg to the client
 */
function send_youtube_audio_as_file(string $url, string $format, string $isrc): void
{
    // Format MIME type mapping
    $mime_types = [
        'mp3'  => 'audio/mpeg',
        'wav'  => 'audio/wav',
        'flac' => 'audio/flac'
    ];

    $mime = $mime_types[$format] ?? 'application/octet-stream';

    // Set download headers
    header("Content-Type: $mime");
    header("Content-Disposition: attachment; filename=\"$isrc.$format\"");
    header('Cache-Control: no-cache');

    // Paths to ffmpeg and yt-dlp
    $ffmpeg = escapeshellcmd('/home/h/hglenn2/ffmpeg/ffmpeg'); 
    $yt_dlp = escapeshellcmd('/home/h/hglenn2/public_html/api/yoinkify/yt-dlp'); 

    // yt-dlp (download audio) to ffmpeg (convert/stream) to stdout
    $cmd = "$yt_dlp --cache-dir " . escapeshellarg('/home/h/hglenn2/tmp') .
           " -f bestaudio -o - " . escapeshellarg($url) .
           " | $ffmpeg -i pipe:0 -vn -f $format pipe:1";

    // Setup process I/O streams
    $descriptorspec = [
        0 => ["pipe", "r"],  // stdin
        1 => ["pipe", "w"],  // stdout (browser)
        2 => ["pipe", "w"],  // stderr (errors)
    ];

    $process = proc_open($cmd, $descriptorspec, $pipes);

    if (is_resource($process)) {
        // Stream ffmpeg output directly to browser
        while (!feof($pipes[1])) {
            echo fread($pipes[1], 8192);
            flush();
        }

        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $exit_code = proc_close($process);

        // Handle conversion errors
        if ($exit_code !== 0) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode([
                "error" => "Conversion failed",
                "details" => $errors
            ]);
        }
    } else {
        // If process could not be started
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(["error" => "Failed to start process"]);
    }
}
