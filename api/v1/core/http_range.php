<?php
/**
 * HTTP byte-range decisions for GET /app/download — the resume contract.
 *
 * Pure: no I/O, no globals, no dependencies — fully unit-testable.
 * Single ranges only (RFC 7233): multi-range or malformed headers are
 * answered with the full representation (200), which any conforming
 * client must accept.
 *
 * The paired client is background_downloader on the phone: it probes
 * Accept-Ranges, resumes with `Range: bytes=N-` and validates the resume
 * with `If-Range` against this endpoint's ETag (the served file's
 * SHA-256), so bytes can never be stitched across two different releases.
 *
 * @return array{mode:'full'|'partial'|'unsatisfiable',start:int,length:int}
 *   full           → serve the entire object with 200
 *   partial        → serve [start, start+length) with 206
 *   unsatisfiable  → answer 416 (range starts beyond the object)
 */
function fkssResolveByteRange(string $rangeHeader, string $ifRange, int $size, string $etag): array
{
    $full = ['mode' => 'full', 'start' => 0, 'length' => $size];
    $rangeHeader = trim($rangeHeader);
    if ($rangeHeader === '' || $size <= 0) {
        return $full;
    }
    // If-Range: honor the range only while the client's validator still
    // matches this exact entity. Weak validators (W/) are never usable.
    $client = trim($ifRange);
    if ($client !== '') {
        if ($client[0] === 'W' || !hash_equals($etag, trim($client, '"'))) {
            return $full;
        }
    }
    if (!preg_match('/^bytes=(\d*)-(\d*)$/', $rangeHeader, $m)) {
        return $full; // multi-range or unknown unit → full representation
    }
    $startRaw = $m[1];
    $endRaw = $m[2];
    if ($startRaw === '' && $endRaw === '') {
        return $full;
    }
    if ($startRaw === '') {
        // Suffix range: the last N bytes ("bytes=-N").
        $suffix = (int)$endRaw;
        if ($suffix <= 0) {
            return ['mode' => 'unsatisfiable', 'start' => 0, 'length' => 0];
        }
        $start = max(0, $size - $suffix);
        return ['mode' => 'partial', 'start' => $start, 'length' => $size - $start];
    }
    $start = (int)$startRaw;
    if ($start >= $size) {
        return ['mode' => 'unsatisfiable', 'start' => 0, 'length' => 0];
    }
    if ($endRaw === '') {
        $end = $size - 1;
    } else {
        $end = (int)$endRaw;
        if ($end < $start) {
            return $full; // invalid spec (last < first) → ignore the header
        }
        $end = min($end, $size - 1);
    }
    return ['mode' => 'partial', 'start' => $start, 'length' => $end - $start + 1];
}
