<?php
// Router for a local-loopback PHP built-in server, started only by
// G2GServiceFetchAttributesStatusTest, so that test exercises the real cURL +
// HTTP-status logic in G2GService::fetchProductAttributes() instead of mocking
// around it. Never contacts anything outside 127.0.0.1.

$uri = $_SERVER['REQUEST_URI'] ?? '';

if (str_contains($uri, '/v2/products/missing-id/attributes')) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['code' => 40401, 'message' => 'Product not found']);
    exit;
}

if (str_contains($uri, '/v2/products/good-id/attributes')) {
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(['payload' => ['attribute_group_list' => [['id' => 'grp-1']]]]);
    exit;
}

http_response_code(500);
echo json_encode(['error' => 'unexpected path: ' . $uri]);
