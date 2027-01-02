<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Vendra API</title>
    <link rel="stylesheet" href="https://unpkg.com/@stoplight/elements@9.0.29/styles.min.css">
    <script src="https://unpkg.com/@stoplight/elements@9.0.29/web-components.min.js"></script>
    <style>html, body { margin: 0; height: 100%; }</style>
</head>
<body>
    <elements-api
        apiDescriptionUrl="{{ $document }}"
        router="hash"
        layout="sidebar"
        tryItCredentialsPolicy="omit"
    ></elements-api>
</body>
</html>
