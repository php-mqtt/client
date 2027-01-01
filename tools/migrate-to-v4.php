<?php

declare(strict_types=1);

/*
 * Deterministic, dependency-free migration helper for php-mqtt/client 4.x.
 *
 * Usage:
 *   php tools/migrate-to-v4.php [--dry-run|--write|--check] [--endpoint] <file-or-directory>...
 *
 * The default rules only apply lossless renames:
 *   - MqttClient (root class/import/type hints) -> Mqtt3Client
 *   - protocol version constants -> Mqtt3ProtocolVersion enum cases
 *   - QoS constants -> QualityOfService constants
 *   - MessageType::CASE() -> MessageType::CASE and simple ->equals(...) comparisons
 *
 * Pass --endpoint to also rewrite Mqtt3Client/Mqtt5Client constructors from host/port
 * arguments to Endpoint::createTcp(...). This assumes plain TCP; TLS, WebSocket and proxy
 * applications must choose the matching Endpoint factory manually.
 *
 * Persistence contracts, TLS setters, factories, server redirects and other semantic
 * changes are intentionally left to manual migration.
 */

const MIGRATOR_VERSION = '1.0.0';

const MESSAGE_TYPE_CASES = [
    'CONNECT',
    'CONNECT_ACKNOWLEDGEMENT',
    'PUBLISH',
    'PUBLISH_ACKNOWLEDGEMENT',
    'PUBLISH_RECEIPT',
    'PUBLISH_RELEASE',
    'PUBLISH_COMPLETE',
    'SUBSCRIBE',
    'SUBSCRIBE_ACKNOWLEDGEMENT',
    'UNSUBSCRIBE',
    'UNSUBSCRIBE_ACKNOWLEDGEMENT',
    'PING_REQUEST',
    'PING_RESPONSE',
    'DISCONNECT',
    'AUTH',
];

const QOS_CONSTANT_MAP = [
    'QOS_AT_MOST_ONCE'  => 'AT_MOST_ONCE',
    'QOS_AT_LEAST_ONCE' => 'AT_LEAST_ONCE',
    'QOS_EXACTLY_ONCE'  => 'EXACTLY_ONCE',
];

const PROTOCOL_CONSTANT_MAP = [
    'MQTT_3_1'   => 'MQTT_3_1',
    'MQTT_3_1_1' => 'MQTT_3_1_1',
];

/**
 * @param string[] $argv
 */
function printUsage(array $argv): void
{
    $script = $argv[0] ?? 'migrate-to-v4.php';

    fwrite(STDOUT, <<<TEXT
php-mqtt/client v4 migration helper

Usage:
  php {$script} [options] <file-or-directory>...

Options:
  --dry-run   Show files that would change without writing (default)
  --write     Apply changes in place
  --check     Exit with status 1 when any file needs changes (implies --dry-run)
  --endpoint  Also rewrite Mqtt3Client/Mqtt5Client host/port constructors to
              Endpoint::createTcp(...) (plain TCP assumption; review TLS/WS users)
  --help      Show this help

Only deterministic renames and simple constructor shapes are automated. Custom
repositories, TLS setter calls, WebSocket factories, custom transports and
server redirection require manual migration. See MIGRATE_2.x_to_4.x.md.
TEXT);
    fwrite(STDOUT, "\n");
}

/**
 * @param string[] $argv
 * @return array{mode:string, rewriteEndpoints:bool, paths:string[]}
 */
function parseCli(array $argv): array
{
    $mode             = 'dry-run';
    $rewriteEndpoints = false;
    $paths            = [];
    $modeSet          = false;

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            printUsage($argv);
            exit(0);
        }

        if ($argument === '--dry-run' || $argument === '--write' || $argument === '--check') {
            $nextMode = ltrim($argument, '-');
            if ($modeSet && $nextMode !== $mode) {
                fwrite(STDERR, "Only one of --dry-run, --write and --check may be used.\n");
                exit(2);
            }

            $mode    = match ($argument) {
                '--write' => 'write',
                '--check' => 'check',
                default  => 'dry-run',
            };
            $modeSet = true;
            continue;
        }

        if ($argument === '--endpoint') {
            $rewriteEndpoints = true;
            continue;
        }

        if (str_starts_with($argument, '-')) {
            fwrite(STDERR, "Unknown option: {$argument}\n");
            printUsage($argv);
            exit(2);
        }

        $paths[] = $argument;
    }

    if ($paths === []) {
        fwrite(STDERR, "No files or directories given.\n");
        printUsage($argv);
        exit(2);
    }

    return [
        'mode'             => $mode,
        'rewriteEndpoints' => $rewriteEndpoints,
        'paths'            => $paths,
    ];
}

/**
 * Collects PHP files from the given paths.
 *
 * @param string[] $paths
 * @return string[]
 */
function collectPhpFiles(array $paths): array
{
    $files = [];

    foreach ($paths as $path) {
        if (!file_exists($path)) {
            fwrite(STDERR, "Path does not exist: {$path}\n");
            exit(2);
        }

        if (is_file($path)) {
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'php') {
                $files[] = $path;
            }
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                static function (SplFileInfo $file): bool {
                    $name = $file->getFilename();

                    return !in_array($name, ['.git', 'vendor', 'node_modules', '.ci', 'cache'], true);
                }
            )
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }

    sort($files);

    return $files;
}

/**
 * Tokenizes PHP source and attaches byte offsets to every token.
 *
 * @return array<int, array{id:?int, text:string, offset:int, end:int}>
 */
function tokenizeWithOffsets(string $source): array
{
    $tokens = token_get_all($source);
    $result = [];
    $offset = 0;

    foreach ($tokens as $token) {
        if (is_array($token)) {
            $id   = $token[0];
            $text = $token[1];
        } else {
            $id   = null;
            $text = $token;
        }

        $end      = $offset + strlen($text);
        $result[] = ['id' => $id, 'text' => $text, 'offset' => $offset, 'end' => $end];
        $offset   = $end;
    }

    return $result;
}

/**
 * @param array{id:?int, text:string, offset:int, end:int} $token
 */
function isIgnoredToken(array $token): bool
{
    return in_array($token['id'], [
        T_COMMENT,
        T_DOC_COMMENT,
        T_CONSTANT_ENCAPSED_STRING,
        T_ENCAPSED_AND_WHITESPACE,
        T_INLINE_HTML,
        T_START_HEREDOC,
        T_END_HEREDOC,
    ], true);
}

/**
 * @param array{id:?int, text:string, offset:int, end:int} $token
 */
function isWhitespaceOrComment(array $token): bool
{
    return $token['id'] === T_WHITESPACE
        || $token['id'] === T_COMMENT
        || $token['id'] === T_DOC_COMMENT;
}

function findNextSignificantToken(array $tokens, int $start): ?int
{
    $count = count($tokens);

    for ($i = $start; $i < $count; $i++) {
        if (!isWhitespaceOrComment($tokens[$i])) {
            return $i;
        }
    }

    return null;
}

function shortClassName(string $name): string
{
    $name = ltrim($name, '\\');
    $pos  = strrpos($name, '\\');

    return $pos === false ? $name : substr($name, $pos + 1);
}

/**
 * Returns the property name of a named argument, or null for a positional argument.
 */
function namedArgumentName(string $argument): ?string
{
    if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*:/', $argument, $matches) !== 1) {
        return null;
    }

    return $matches[1];
}

/**
 * Returns the exclusive index after a line comment starting at the given offset.
 */
function findLineCommentEnd(string $source, int $start): int
{
    $newline = strpos($source, "\n", $start);

    return $newline === false ? strlen($source) : $newline + 1;
}

/**
 * Returns the exclusive index after a block comment starting at the given offset.
 */
function findBlockCommentEnd(string $source, int $start): int
{
    $end = strpos($source, '*/', $start + 2);

    return $end === false ? strlen($source) : $end + 2;
}

/**
 * Returns the exclusive index after a quoted string starting at the given offset.
 */
function findQuotedStringEnd(string $source, int $start, string $quote): int
{
    $length = strlen($source);
    $index  = $start + 1;

    while ($index < $length) {
        $char = $source[$index];

        if ($char === '\\') {
            $index += 2;
            continue;
        }

        if ($char === $quote) {
            return $index + 1;
        }

        $index++;
    }

    return $length;
}

/**
 * Splits a PHP argument list on top-level commas.
 *
 * @return string[]
 */
function splitTopLevelArgs(string $arguments): array
{
    $parts   = [];
    $current = '';
    $depth   = 0;
    $length  = strlen($arguments);
    $index   = 0;

    while ($index < $length) {
        $char = $arguments[$index];
        $next = $index + 1 < $length ? $arguments[$index + 1] : '';

        if ($char === '/' && $next === '/') {
            $end      = findLineCommentEnd($arguments, $index);
            $current .= substr($arguments, $index, $end - $index);
            $index    = $end;
            continue;
        }

        if ($char === '#') {
            $end      = findLineCommentEnd($arguments, $index);
            $current .= substr($arguments, $index, $end - $index);
            $index    = $end;
            continue;
        }

        if ($char === '/' && $next === '*') {
            $end      = findBlockCommentEnd($arguments, $index);
            $current .= substr($arguments, $index, $end - $index);
            $index    = $end;
            continue;
        }

        if ($char === '\'' || $char === '"' || $char === '`') {
            $end      = findQuotedStringEnd($arguments, $index, $char);
            $current .= substr($arguments, $index, $end - $index);
            $index    = $end;
            continue;
        }

        if ($char === '(' || $char === '[' || $char === '{') {
            $depth++;
        } elseif ($char === ')' || $char === ']' || $char === '}') {
            $depth--;
        }

        if ($char === ',' && $depth === 0) {
            $parts[] = trim($current);
            $current = '';
            $index++;
            continue;
        }

        $current .= $char;
        $index++;
    }

    $last = trim($current);
    if ($last !== '') {
        $parts[] = $last;
    }

    return $parts;
}

/**
 * Rewrites identifiers, constants, MessageType methods and simple equals() calls outside
 * strings and comments.
 *
 * @return array{source:string, changes:array<string,int>, warnings:string[], needs:string[]}
 */
function rewriteIdentifiers(string $source): array
{
    $tokens          = tokenizeWithOffsets($source);
    $importsContract = preg_match('/\buse\s+\\\\?PhpMqtt\\\\Client\\\\Contracts\\\\MqttClient\b/', $source) === 1;
    $changes         = [
        'MqttClient to Mqtt3Client'         => 0,
        'Protocol constants to enum'        => 0,
        'QoS constants to QualityOfService' => 0,
        'MessageType enum rewrites'         => 0,
        'equals() to strict comparison'     => 0,
    ];
    $warnings        = [];
    $needs           = [];
    $output          = '';

    if ($importsContract) {
        $warnings[] = 'Contracts\\MqttClient import detected; bare MqttClient references were left unchanged.';
    }

    $count = count($tokens);
    $index = 0;
    while ($index < $count) {
        $token = $tokens[$index];

        if (isIgnoredToken($token)) {
            $output .= $token['text'];
            $index++;
            continue;
        }

        $constantRewrite = rewriteClassConstantAccess($tokens, $index, $changes, $needs);
        if ($constantRewrite !== null) {
            $output .= $constantRewrite['text'];
            $index   = $constantRewrite['nextIndex'];
            continue;
        }

        $classRewrite = rewriteClassReference($token, $importsContract, $changes, $needs);
        if ($classRewrite !== null) {
            $output .= $classRewrite;
            $index++;
            continue;
        }

        $messageTypeRewrite = rewriteMessageTypeCall($tokens, $index, $token['text'], $changes);
        if ($messageTypeRewrite !== null) {
            $output .= $messageTypeRewrite['text'];
            $index   = $messageTypeRewrite['nextIndex'];
            continue;
        }

        $output .= $token['text'];
        $index++;
    }

    // Convert simple $value->equals(MessageType::CASE) chains to === comparisons.
    $equalsCount = 0;
    $output      = rewriteEqualsComparisons($output, $equalsCount);
    $changes['equals() to strict comparison'] += $equalsCount;

    return [
        'source'   => $output,
        'changes'  => array_filter($changes, static fn (int $count): bool => $count > 0),
        'warnings' => $warnings,
        'needs'    => array_values(array_unique($needs)),
    ];
}

/**
 * Rewrites protocol/QoS constant accesses such as MqttClient::MQTT_3_1.
 *
 * @param array<int, array{id:?int, text:string, offset:int, end:int}> $tokens
 * @param array<string,int> $changes
 * @param string[] $needs
 * @return array{text:string, nextIndex:int}|null
 */
function rewriteClassConstantAccess(array $tokens, int $index, array &$changes, array &$needs): ?array
{
    $token = $tokens[$index];
    if (!isClassNameToken($token)) {
        return null;
    }

    $short     = shortClassName($token['text']);
    $scopeNext = findNextSignificantToken($tokens, $index + 1);
    if ($scopeNext === null || $tokens[$scopeNext]['text'] !== '::') {
        return null;
    }

    if (!in_array($short, ['MqttClient', 'Mqtt3Client', 'Mqtt5Client', 'BaseMessageProcessor'], true)) {
        return null;
    }

    $constNext = findNextSignificantToken($tokens, $scopeNext + 1);
    if ($constNext === null || $tokens[$constNext]['id'] !== T_STRING) {
        return null;
    }

    $constant = $tokens[$constNext]['text'];
    if (isset(PROTOCOL_CONSTANT_MAP[$constant])) {
        $changes['Protocol constants to enum']++;
        $needs[] = 'PhpMqtt\\Client\\Mqtt3ProtocolVersion';

        return ['text' => 'Mqtt3ProtocolVersion::' . PROTOCOL_CONSTANT_MAP[$constant], 'nextIndex' => $constNext + 1];
    }

    if (isset(QOS_CONSTANT_MAP[$constant])) {
        $changes['QoS constants to QualityOfService']++;
        $needs[] = 'PhpMqtt\\Client\\QualityOfService';

        return ['text' => 'QualityOfService::' . QOS_CONSTANT_MAP[$constant], 'nextIndex' => $constNext + 1];
    }

    return null;
}

/**
 * Rewrites class references to the MqttClient alias.
 *
 * @param array{id:?int, text:string, offset:int, end:int} $token
 * @param array<string,int> $changes
 * @param string[] $needs
 */
function rewriteClassReference(array $token, bool $importsContract, array &$changes, array &$needs): ?string
{
    $text = $token['text'];

    if ($token['id'] === T_NAME_FULLY_QUALIFIED && ltrim($text, '\\') === 'PhpMqtt\\Client\\MqttClient') {
        $changes['MqttClient to Mqtt3Client']++;

        return '\\PhpMqtt\\Client\\Mqtt3Client';
    }

    if ($token['id'] === T_NAME_QUALIFIED && $text === 'PhpMqtt\\Client\\MqttClient') {
        $changes['MqttClient to Mqtt3Client']++;

        return 'PhpMqtt\\Client\\Mqtt3Client';
    }

    if ($token['id'] === T_STRING && $text === 'MqttClient' && !$importsContract) {
        $changes['MqttClient to Mqtt3Client']++;
        $needs[] = 'PhpMqtt\\Client\\Mqtt3Client';

        return 'Mqtt3Client';
    }

    return null;
}

/**
 * Rewrites MessageType::PUBLISH() to MessageType::PUBLISH.
 *
 * @param array<int, array{id:?int, text:string, offset:int, end:int}> $tokens
 * @param array<string,int> $changes
 * @return array{text:string, nextIndex:int}|null
 */
function rewriteMessageTypeCall(array $tokens, int $index, string $text, array &$changes): ?array
{
    $token = $tokens[$index];
    if (!isClassNameToken($token) || shortClassName($text) !== 'MessageType') {
        return null;
    }

    $scopeNext = findNextSignificantToken($tokens, $index + 1);
    if ($scopeNext === null || $tokens[$scopeNext]['text'] !== '::') {
        return null;
    }

    $caseNext = findNextSignificantToken($tokens, $scopeNext + 1);
    if ($caseNext === null || $tokens[$caseNext]['id'] !== T_STRING
        || !in_array($tokens[$caseNext]['text'], MESSAGE_TYPE_CASES, true)
    ) {
        return null;
    }

    $openParen  = findNextSignificantToken($tokens, $caseNext + 1);
    $closeParen = $openParen !== null ? findNextSignificantToken($tokens, $openParen + 1) : null;
    if ($openParen === null || $tokens[$openParen]['text'] !== '('
        || $closeParen === null || $tokens[$closeParen]['text'] !== ')'
    ) {
        return null;
    }

    $changes['MessageType enum rewrites']++;

    return ['text' => $text . '::' . $tokens[$caseNext]['text'], 'nextIndex' => $closeParen + 1];
}

/**
 * @param array{id:?int, text:string, offset:int, end:int} $token
 */
function isClassNameToken(array $token): bool
{
    return $token['id'] === T_STRING
        || $token['id'] === T_NAME_QUALIFIED
        || $token['id'] === T_NAME_FULLY_QUALIFIED;
}

/**
 * Applies the equals() rewrite only outside strings and comments.
 */
function rewriteEqualsComparisons(string $source, int &$count): string
{
    $pattern = '/(\$[A-Za-z_][A-Za-z0-9_]*(?:->[A-Za-z_][A-Za-z0-9_]*(?:\(\))?)*)->equals\(\s*(\\\\?PhpMqtt\\\\Client\\\\MessageType|\\\\?MessageType)::([A-Z_]+)(?:\(\))?\s*\)/';
    $ignored = [];

    foreach (tokenizeWithOffsets($source) as $token) {
        if (isIgnoredToken($token)) {
            $ignored[] = [$token['offset'], $token['end']];
        }
    }

    if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
        return $source;
    }

    $replacements = [];
    foreach ($matches as $match) {
        $offset = $match[0][1];

        foreach ($ignored as [$start, $end]) {
            if ($offset >= $start && $offset < $end) {
                continue 2;
            }
        }

        if (!in_array($match[3][0], MESSAGE_TYPE_CASES, true)) {
            continue;
        }

        $replacements[] = [
            'offset'      => $offset,
            'length'      => strlen($match[0][0]),
            'replacement' => $match[1][0] . ' === ' . $match[2][0] . '::' . $match[3][0],
        ];
    }

    if ($replacements === []) {
        return $source;
    }

    usort($replacements, static fn (array $a, array $b): int => $b['offset'] <=> $a['offset']);

    foreach ($replacements as $replacement) {
        $source = substr_replace($source, $replacement['replacement'], $replacement['offset'], $replacement['length']);
        $count++;
    }

    return $source;
}

function looksLikeEndpointExpression(string $expression): bool
{
    $expression = trim($expression);

    return preg_match('/^(?:\\\\?PhpMqtt\\\\Client\\\\)?Endpoint::/', $expression) === 1
        || preg_match('/^new\s+(?:\\\\?PhpMqtt\\\\Client\\\\)?Endpoint\b/i', $expression) === 1
        || preg_match('/^\$endpoint\b/i', $expression) === 1;
}

/**
 * Rewrites Mqtt3Client/Mqtt5Client host/port constructor arguments to Endpoint::createTcp(...).
 *
 * @return array{source:string, changes:array<string,int>, warnings:string[], needs:string[]}
 */
function rewriteClientConstructors(string $source): array
{
    $tokens   = tokenizeWithOffsets($source);
    $edits    = [];
    $changes  = ['Client constructor to Endpoint' => 0];
    $warnings = [];
    $needs    = [];
    $count    = count($tokens);
    $index    = 0;

    while ($index < $count) {
        $token = $tokens[$index];
        if ($token['id'] !== T_NEW) {
            $index++;
            continue;
        }

        $classIndex = findNextSignificantToken($tokens, $index + 1);
        if ($classIndex === null || !isClassNameToken($tokens[$classIndex])) {
            $index++;
            continue;
        }

        $className = shortClassName($tokens[$classIndex]['text']);
        if (!in_array($className, ['Mqtt3Client', 'Mqtt5Client'], true)) {
            $index++;
            continue;
        }

        $openIndex = findNextSignificantToken($tokens, $classIndex + 1);
        if ($openIndex === null || $tokens[$openIndex]['text'] !== '(') {
            $index++;
            continue;
        }

        $closeIndex = findMatchingParenthesisToken($tokens, $openIndex);
        if ($closeIndex === null) {
            $index++;
            continue;
        }

        $argumentsStart = $tokens[$openIndex]['end'];
        $argumentsEnd   = $tokens[$closeIndex]['offset'];
        $rawArguments   = substr($source, $argumentsStart, $argumentsEnd - $argumentsStart);

        if (trim($rawArguments) !== '') {
            $rewritten = rewriteConstructorArguments($className, $rawArguments, $warnings);
            if ($rewritten !== null) {
                $edits[] = [
                    'offset'      => $argumentsStart,
                    'length'      => $argumentsEnd - $argumentsStart,
                    'replacement' => $rewritten,
                ];
                $changes['Client constructor to Endpoint']++;
                $needs[] = 'PhpMqtt\\Client\\Endpoint';
            }
        }

        // Skip nested constructor matches so argument edits cannot overlap.
        $index = $closeIndex + 1;
    }

    usort($edits, static fn (array $a, array $b): int => $b['offset'] <=> $a['offset']);

    foreach ($edits as $edit) {
        $source = substr_replace($source, $edit['replacement'], $edit['offset'], $edit['length']);
    }

    return [
        'source'   => $source,
        'changes'  => $changes,
        'warnings' => $warnings,
        'needs'    => $needs,
    ];
}

/**
 * Returns the index of the matching closing parenthesis for the given opening token.
 *
 * @param array<int, array{id:?int, text:string, offset:int, end:int}> $tokens
 */
function findMatchingParenthesisToken(array $tokens, int $openIndex): ?int
{
    $depth = 0;
    $count = count($tokens);
    $index = $openIndex;

    while ($index < $count) {
        if ($tokens[$index]['text'] === '(') {
            $depth++;
        } elseif ($tokens[$index]['text'] === ')') {
            $depth--;

            if ($depth === 0) {
                return $index;
            }
        }

        $index++;
    }

    return null;
}

/**
 * @param string[] $warnings
 */
function rewriteConstructorArguments(string $className, string $rawArguments, array &$warnings): ?string
{
    $arguments = splitTopLevelArgs($rawArguments);
    if ($arguments === []) {
        return null;
    }

    $named = [];
    foreach ($arguments as $index => $argument) {
        $name = namedArgumentName($argument);
        if ($name !== null) {
            $named[$index] = $name;
        }
    }

    if (in_array('endpoint', $named, true)) {
        return null;
    }

    $multiline   = str_contains($rawArguments, "\n");
    $trailingComma = preg_match('/,\s*$/', $rawArguments) === 1;

    // Positional host/port arguments (optionally followed by named arguments).
    if (!isset($named[0])) {
        $host = trim($arguments[0]);
        if (looksLikeEndpointExpression($host)) {
            return null;
        }

        $port    = null;
        $consume = 1;
        if (isset($arguments[1]) && !isset($named[1])) {
            $port    = trim($arguments[1]);
            $consume = 2;
        }

        $endpointExpression = 'Endpoint::createTcp(' . $host . ($port !== null ? ', ' . $port : '') . ')';
        $newArguments       = array_merge([$endpointExpression], array_slice($arguments, $consume));

        return formatArgumentList($newArguments, $multiline, $trailingComma);
    }

    // Named host/port arguments.
    $hostIndex = array_search('host', $named, true);
    $portIndex = array_search('port', $named, true);

    if ($hostIndex === false) {
        if ($portIndex !== false) {
            $warnings[] = sprintf('%s::__construct() has a named port without host; left unchanged.', $className);
        }

        return null;
    }

    $hostValue = trim(substr($arguments[$hostIndex], strpos($arguments[$hostIndex], ':') + 1));
    $portValue = null;
    if ($portIndex !== false) {
        $portValue = trim(substr($arguments[$portIndex], strpos($arguments[$portIndex], ':') + 1));
    }

    $insertAt = $portIndex !== false ? min($hostIndex, $portIndex) : $hostIndex;
    $endpointArgument = 'endpoint: Endpoint::createTcp(' . $hostValue . ($portValue !== null ? ', ' . $portValue : '') . ')';
    $newArguments     = [];

    foreach ($arguments as $index => $argument) {
        if ($index === $insertAt) {
            $newArguments[] = $endpointArgument;
        }

        if ($index === $hostIndex || $index === $portIndex) {
            continue;
        }

        $newArguments[] = $argument;
    }

    return formatArgumentList($newArguments, $multiline, $trailingComma);
}

/**
 * @param string[] $arguments
 */
function formatArgumentList(array $arguments, bool $multiline, bool $trailingComma): string
{
    if (!$multiline) {
        $suffix = $trailingComma ? ',' : '';

        return implode(', ', $arguments) . $suffix;
    }

    return "\n    " . implode(",\n    ", $arguments) . ",\n";
}

/**
 * Adds missing `use` imports near the top of the file.
 *
 * @param string[] $fqcnClasses
 */
function ensureImports(string $source, array $fqcnClasses): string
{
    $missing = [];

    foreach (array_unique($fqcnClasses) as $fqcn) {
        $short = shortClassName($fqcn);
        if (preg_match('/\buse\s+\\\\?' . preg_quote($fqcn, '/') . '\s*(?:;|as\s)/', $source) === 1) {
            continue;
        }

        if (preg_match('/\bclass\s+' . preg_quote($short, '/') . '\b/', $source) === 1) {
            continue;
        }

        $missing[] = $fqcn;
    }

    if ($missing === []) {
        return $source;
    }

    $insertOffset = findHeaderInsertOffset($source);
    $lines        = [];
    foreach ($missing as $fqcn) {
        $lines[] = 'use ' . $fqcn . ';';
    }

    $addition = implode("\n", $lines) . "\n";
    $before   = substr($source, 0, $insertOffset);
    $after    = ltrim(substr($source, $insertOffset), "\r\n");

    if ($before !== '' && !str_ends_with($before, "\n")) {
        $before .= "\n";
    }

    return $before . $addition . ($after !== '' ? "\n" . $after : '');
}

/**
 * Finds the byte offset after the open tag, declare statement, namespace and top-level use statements.
 */
function findHeaderInsertOffset(string $source): int
{
    $tokens      = tokenizeWithOffsets($source);
    $count       = count($tokens);
    $insertAfter = 0;
    $index       = 0;

    while ($index < $count) {
        $token = $tokens[$index];

        if ($token['id'] === T_OPEN_TAG) {
            $insertAfter = $token['end'];
            $index++;
            continue;
        }

        if (isWhitespaceOrComment($token)) {
            $index++;
            continue;
        }

        if (!in_array($token['id'], [T_DECLARE, T_NAMESPACE, T_USE], true)) {
            break;
        }

        $statementEnd = findStatementTerminatorToken($tokens, $index);
        if ($statementEnd === null) {
            break;
        }

        $insertAfter = $tokens[$statementEnd]['end'];
        $index       = $statementEnd + 1;
    }

    return $insertAfter;
}

/**
 * Returns the index of the next semicolon or opening brace starting at the given token.
 *
 * @param array<int, array{id:?int, text:string, offset:int, end:int}> $tokens
 */
function findStatementTerminatorToken(array $tokens, int $start): ?int
{
    $count = count($tokens);
    $index = $start;

    while ($index < $count) {
        if ($tokens[$index]['text'] === ';' || $tokens[$index]['text'] === '{') {
            return $index;
        }

        $index++;
    }

    return null;
}

/**
 * Scans for leftover patterns that need manual migration and returns warning strings.
 *
 * @return string[]
 */
function manualMigrationWarnings(string $source): array
{
    $warnings = [];

    if (preg_match('/createWithWebSockets\s*\(/', $source) === 1) {
        $warnings[] = 'createWithWebSockets() found; replace it with a ws/wss Endpoint manually.';
    }

    if (preg_match('/->set(?:UseTls|Tls[A-Za-z0-9_]*)\s*\(/', $source) === 1) {
        $warnings[] = 'ConnectionSettings TLS setter call found; move TLS settings to TlsSettings on the Endpoint manually.';
    }

    if (preg_match('/->equals\s*\(/', $source) === 1) {
        $warnings[] = '->equals() call found; review whether it compares MessageType enum cases.';
    }

    if (preg_match('/PendingMessage|PublishedMessage|SubscribeRequest|UnsubscribeRequest/', $source) === 1) {
        $warnings[] = 'Removed v3 repository class reference found; rewrite the custom Repository implementation manually.';
    }

    return $warnings;
}

/**
 * @return array{source:string, changes:array<string,int>, warnings:string[]}
 */
function migrateSource(string $source, bool $rewriteEndpoints): array
{
    $changes  = [];
    $warnings = [];
    $needs    = [];

    $result  = rewriteIdentifiers($source);
    $source  = $result['source'];
    $needs   = array_merge($needs, $result['needs']);
    $warnings = array_merge($warnings, $result['warnings']);
    foreach ($result['changes'] as $rule => $count) {
        $changes[$rule] = ($changes[$rule] ?? 0) + $count;
    }

    if ($rewriteEndpoints) {
        $result = rewriteClientConstructors($source);
        $source = $result['source'];
        $needs  = array_merge($needs, $result['needs']);
        $warnings = array_merge($warnings, $result['warnings']);
        foreach ($result['changes'] as $rule => $count) {
            if ($count > 0) {
                $changes[$rule] = ($changes[$rule] ?? 0) + $count;
            }
        }
    }

    $source = ensureImports($source, $needs);
    $warnings = array_merge($warnings, manualMigrationWarnings($source));

    return [
        'source'   => $source,
        'changes'  => $changes,
        'warnings' => array_values(array_unique($warnings)),
    ];
}

function main(array $argv): int
{
    $options = parseCli($argv);
    $files   = collectPhpFiles($options['paths']);

    $changedFiles = 0;
    $totalChanges = [];

    foreach ($files as $file) {
        $original = file_get_contents($file);
        if ($original === false) {
            fwrite(STDERR, "Could not read {$file}\n");
            return 2;
        }

        $result = migrateSource($original, $options['rewriteEndpoints']);
        $warnings = $result['warnings'];

        if ($result['source'] === $original) {
            if ($warnings !== []) {
                fwrite(STDOUT, "OK  {$file}\n");
                foreach ($warnings as $warning) {
                    fwrite(STDOUT, "    warning: {$warning}\n");
                }
            }
            continue;
        }

        $changedFiles++;
        $summary = [];
        foreach ($result['changes'] as $rule => $count) {
            $summary[] = "{$rule} ({$count})";
            $totalChanges[$rule] = ($totalChanges[$rule] ?? 0) + $count;
        }

        fwrite(STDOUT, ($options['mode'] === 'write' ? 'UPD ' : 'NEED') . " {$file}: " . implode(', ', $summary) . "\n");
        foreach ($warnings as $warning) {
            fwrite(STDOUT, "    warning: {$warning}\n");
        }

        if ($options['mode'] === 'write' && file_put_contents($file, $result['source']) === false) {
            fwrite(STDERR, "Could not write {$file}\n");
            return 2;
        }
    }

    fwrite(STDOUT, sprintf(
        "Scanned %d PHP file(s); %d file(s) %s.\n",
        count($files),
        $changedFiles,
        $options['mode'] === 'write' ? 'updated' : 'need changes'
    ));

    if ($options['mode'] === 'check') {
        return $changedFiles > 0 ? 1 : 0;
    }

    return 0;
}

exit(main($argv));
