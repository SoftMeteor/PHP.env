<?php

if (!defined("ENV_FILE_PATH")) {
    define("ENV_FILE_PATH", __DIR__ . DIRECTORY_SEPARATOR . ".env");
}

class ENV
{
    public static function load(?string $path = null, bool $override = false, bool $strict = false): array
    {
        $result = [
            "loaded_keys" => [],
            "skipped_keys" => [],
            "warnings" => [],
        ];

        $envPath = $path ?? self::defaultEnvPath();
        if (!is_file($envPath)) {
            $result["warnings"][] = "ENV file not found: {$envPath}";
            return $result;
        }

        if (!is_readable($envPath)) {
            throw new RuntimeException("ENV file is not readable: {$envPath}");
        }

        $content = file_get_contents($envPath);
        if ($content === false) {
            throw new RuntimeException("Failed to read ENV file: {$envPath}");
        }

        $logicalLines = self::buildLogicalLines($content, $result["warnings"]);
        $initialEnv = self::snapshotExistingEnv();
        $loadedValues = [];

        foreach ($logicalLines as $entry) {
            $lineNumber = $entry["line"];
            $line = $entry["text"];
            $trimmed = trim($line);

            if ($trimmed === "" || $trimmed[0] === "#" || $trimmed[0] === ";") {
                continue;
            }

            if (str_starts_with($trimmed, "export ")) {
                $trimmed = ltrim(substr($trimmed, 7));
            }

            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/s', $trimmed, $matches)) {
                if ($strict) {
                    throw new RuntimeException("Line {$lineNumber}: invalid ENV declaration.");
                }
                $result["warnings"][] = "Line {$lineNumber}: invalid ENV declaration.";
                continue;
            }

            $key = $matches[1];
            $rawValue = $matches[2];
            [$value, $warnings, $fatalError] = self::parseValue($rawValue, $lineNumber, $loadedValues);
            if ($strict && $fatalError !== null) {
                throw new RuntimeException($fatalError);
            }
            foreach ($warnings as $warning) {
                $result["warnings"][] = $warning;
            }

            $wasInitiallyDefined = array_key_exists($key, $initialEnv);
            if (!$override && $wasInitiallyDefined) {
                $result["skipped_keys"][] = $key;
                continue;
            }

            self::setEnv($key, $value);
            $loadedValues[$key] = $value;
            $result["loaded_keys"][] = $key;
        }

        $result["loaded_keys"] = array_values(array_unique($result["loaded_keys"]));
        $result["skipped_keys"] = array_values(array_unique($result["skipped_keys"]));

        return $result;
    }

    private static function defaultEnvPath(): string
    {
        return defined("ENV_FILE_PATH") ? ENV_FILE_PATH : (__DIR__ . DIRECTORY_SEPARATOR . ".env");
    }

    private static function snapshotExistingEnv(): array
    {
        $snapshot = [];

        foreach ($_ENV as $key => $value) {
            if (is_string($key)) {
                $snapshot[$key] = (string) $value;
            }
        }

        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && !array_key_exists($key, $snapshot)) {
                $snapshot[$key] = is_scalar($value) ? (string) $value : "";
            }
        }

        $vars = getenv();
        if (is_array($vars)) {
            foreach ($vars as $key => $value) {
                if (is_string($key) && !array_key_exists($key, $snapshot)) {
                    $snapshot[$key] = (string) $value;
                }
            }
        }

        return $snapshot;
    }

    private static function buildLogicalLines(string $content, array &$warnings): array
    {
        $lines = preg_split("/\r\n|\n|\r/", $content);
        if ($lines === false) {
            return [];
        }

        if (isset($lines[0])) {
            $lines[0] = preg_replace('/^\xEF\xBB\xBF/', "", $lines[0]) ?? $lines[0];
        }

        $logical = [];
        $buffer = "";
        $startLine = 1;

        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;

            if ($buffer === "") {
                $startLine = $lineNumber;
            }

            if (self::endsWithContinuation($line)) {
                $buffer .= self::stripContinuation($line) . "\n";
                continue;
            }

            $buffer .= $line;
            $logical[] = [
                "line" => $startLine,
                "text" => $buffer,
            ];
            $buffer = "";
        }

        if ($buffer !== "") {
            $warnings[] = "Line {$startLine}: dangling line continuation.";
            $logical[] = [
                "line" => $startLine,
                "text" => rtrim($buffer, "\n"),
            ];
        }

        return $logical;
    }

    private static function endsWithContinuation(string $line): bool
    {
        $trimmedRight = rtrim($line);
        if ($trimmedRight === "") {
            return false;
        }

        $backslashCount = 0;
        for ($i = strlen($trimmedRight) - 1; $i >= 0; $i--) {
            if ($trimmedRight[$i] === "\\") {
                $backslashCount++;
                continue;
            }
            break;
        }

        return $backslashCount % 2 === 1;
    }

    private static function stripContinuation(string $line): string
    {
        $trimmedRight = rtrim($line);
        return substr($trimmedRight, 0, -1);
    }

    private static function parseValue(string $rawValue, int $lineNumber, array $loadedValues): array
    {
        $warnings = [];
        $fatalError = null;
        $raw = ltrim($rawValue);

        if ($raw === "") {
            return ["", $warnings, $fatalError];
        }

        $firstChar = $raw[0];
        if ($firstChar === "'") {
            [$value, $tail, $ok] = self::parseSingleQuoted($raw);
            if (!$ok) {
                $warnings[] = "Line {$lineNumber}: unmatched single quote.";
                $fatalError = "Line {$lineNumber}: unmatched single quote.";
                return ["", $warnings, $fatalError];
            }
            if (!self::isCommentOrEmpty($tail)) {
                $warnings[] = "Line {$lineNumber}: trailing characters after quoted value.";
            }
            return [$value, $warnings, $fatalError];
        }

        if ($firstChar === "\"") {
            [$parsed, $tail, $ok] = self::parseDoubleQuoted($raw);
            if (!$ok) {
                $warnings[] = "Line {$lineNumber}: unmatched double quote.";
                $fatalError = "Line {$lineNumber}: unmatched double quote.";
                return ["", $warnings, $fatalError];
            }
            if (!self::isCommentOrEmpty($tail)) {
                $warnings[] = "Line {$lineNumber}: trailing characters after quoted value.";
            }
            [$expanded, $expandWarnings] = self::expandVariables($parsed, $loadedValues, $lineNumber);
            return [$expanded, array_merge($warnings, $expandWarnings), $fatalError];
        }

        $unquoted = self::stripInlineComment($raw);
        [$expanded, $expandWarnings] = self::expandVariables(trim($unquoted), $loadedValues, $lineNumber);
        return [$expanded, array_merge($warnings, $expandWarnings), $fatalError];
    }

    private static function parseSingleQuoted(string $input): array
    {
        $end = strpos($input, "'", 1);
        if ($end === false) {
            return ["", "", false];
        }

        $value = substr($input, 1, $end - 1);
        $tail = substr($input, $end + 1);
        return [$value, $tail, true];
    }

    private static function parseDoubleQuoted(string $input): array
    {
        $out = "";
        $len = strlen($input);
        $escaped = false;

        for ($i = 1; $i < $len; $i++) {
            $ch = $input[$i];

            if ($escaped) {
                $out .= self::translateEscape($ch);
                $escaped = false;
                continue;
            }

            if ($ch === "\\") {
                $escaped = true;
                continue;
            }

            if ($ch === "\"") {
                $tail = substr($input, $i + 1);
                return [$out, $tail, true];
            }

            $out .= $ch;
        }

        return ["", "", false];
    }

    private static function translateEscape(string $char): string
    {
        return match ($char) {
            "n" => "\n",
            "r" => "\r",
            "t" => "\t",
            "\"" => "\"",
            "\\" => "\\",
            "$" => "$",
            default => $char,
        };
    }

    private static function stripInlineComment(string $value): string
    {
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $ch = $value[$i];
            if (($ch === "#" || $ch === ";") && $i > 0 && ctype_space($value[$i - 1])) {
                return substr($value, 0, $i);
            }
        }

        return $value;
    }

    private static function isCommentOrEmpty(string $tail): bool
    {
        $trimmed = ltrim($tail);
        return $trimmed === "" || $trimmed[0] === "#" || $trimmed[0] === ";";
    }

    private static function expandVariables(string $value, array $loadedValues, int $lineNumber): array
    {
        $warnings = [];

        $expanded = preg_replace_callback(
            '/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/',
            static function (array $matches) use ($loadedValues, $lineNumber, &$warnings): string {
                $name = $matches[1];

                if (array_key_exists($name, $loadedValues)) {
                    return $loadedValues[$name];
                }

                if (array_key_exists($name, $_ENV)) {
                    return (string) $_ENV[$name];
                }

                if (array_key_exists($name, $_SERVER)) {
                    $serverValue = $_SERVER[$name];
                    return is_scalar($serverValue) ? (string) $serverValue : "";
                }

                $envValue = getenv($name);
                if ($envValue !== false) {
                    return $envValue;
                }

                $warnings[] = "Line {$lineNumber}: undefined variable \${{$name}} expanded as empty string.";
                return "";
            },
            $value
        );

        if ($expanded === null) {
            return [$value, $warnings];
        }

        return [$expanded, $warnings];
    }

    private static function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }
}

if (!function_exists("env")) {
    function env(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $_ENV)) {
            return $_ENV[$key];
        }

        if (array_key_exists($key, $_SERVER)) {
            return $_SERVER[$key];
        }

        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }

        return $default;
    }
}