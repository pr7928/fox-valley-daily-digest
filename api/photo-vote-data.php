<?php
// Eligible Reader Photo keys for /api/photo-vote.php. Written by photo.py.
if (!defined('FVDD_PHOTOVOTE')) { http_response_code(404); exit; }
return json_decode('{"photos":{"2026-12-01":"2026-11-30"}}', true);
