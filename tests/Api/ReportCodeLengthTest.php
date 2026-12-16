<?php

namespace Comfino\Tests\Api;

use Comfino\Extended\Api\Dto\Plugin\OperationContext;
use Comfino\Order\LoanSelection;

/**
 * ComfinoPay stores report codes in a 20-character column and cuts longer codes, so different codes would be grouped
 * together. Every code the plugin sends must fit.
 */
class ReportCodeLengthTest extends \PHPUnit_Framework_TestCase
{
    private const MAX_CODE_LENGTH = 20;

    public function testLoanSelectionCodesFit(): void
    {
        foreach ((new \ReflectionClass(LoanSelection::class))->getConstants() as $name => $value) {
            if (strpos($name, 'CODE_') === 0) {
                $this->assertLessThanOrEqual(self::MAX_CODE_LENGTH, strlen($value), $name);
            }
        }

        $this->assertSame('LOAN_SEL_DEFAULTED', LoanSelection::CODE_DEFAULTED);
    }

    public function testOperationContextsFit(): void
    {
        foreach ((new \ReflectionClass(OperationContext::class))->getConstants() as $name => $value) {
            if (is_string($value)) {
                $this->assertLessThanOrEqual(self::MAX_CODE_LENGTH, strlen($value), "OperationContext::$name");
            }
        }
    }

    public function testCodeConstantsInSourcesFit(): void
    {
        foreach ($this->getSourceFiles() as $file) {
            preg_match_all(
                "/const\\s+(\\w*CODE\\w*)\\s*=\\s*'([^']*)'/",
                file_get_contents($file),
                $matches,
                PREG_SET_ORDER
            );

            foreach ($matches as $match) {
                $this->assertLessThanOrEqual(self::MAX_CODE_LENGTH, strlen($match[2]), "$match[1] in $file");
            }
        }
    }

    public function testLiteralCodesPassedToSendErrorAndSendWarningFit(): void
    {
        foreach ($this->getSourceFiles() as $file) {
            foreach ($this->findLiteralCodeArguments($file) as $code) {
                $this->assertLessThanOrEqual(self::MAX_CODE_LENGTH, strlen($code), "'$code' in $file");
            }
        }
    }

    public function testScannerFindsLiteralCodes(): void
    {
        $fixture = tempnam(sys_get_temp_dir(), 'comfino-codes');
        file_put_contents(
            $fixture,
            "<?php\nErrorLogger::sendWarning('category', OperationContext::Unknown, 'SOME_CODE', sprintf('%d', 1));\n" .
            "ErrorLogger::sendError(\$e, 'context', (string) \$e->getCode(), 'message');\n"
        );

        try {
            $this->assertSame(['SOME_CODE'], $this->findLiteralCodeArguments($fixture));
        } finally {
            unlink($fixture);
        }
    }

    /**
     * Literal string error codes (third argument) of every sendError()/sendWarning() call in a file.
     *
     * @return string[]
     */
    private function findLiteralCodeArguments(string $file): array
    {
        $tokens = array_values(array_filter(
            token_get_all(file_get_contents($file)),
            static function ($token): bool {
                return !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
            }
        ));
        $codes = [];

        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_STRING ||
                !in_array($token[1], ['sendError', 'sendWarning'], true)
            ) {
                continue;
            }

            if (($tokens[$index + 1] ?? null) !== '(' || $this->isDeclaration($tokens, $index)) {
                continue;
            }

            $arguments = $this->splitArguments($tokens, $index + 2);

            if (isset($arguments[2]) && count($arguments[2]) === 1 && is_array($arguments[2][0]) &&
                $arguments[2][0][0] === T_CONSTANT_ENCAPSED_STRING
            ) {
                $codes[] = stripslashes(substr($arguments[2][0][1], 1, -1));
            }
        }

        return $codes;
    }

    private function isDeclaration(array $tokens, int $index): bool
    {
        return isset($tokens[$index - 1]) && is_array($tokens[$index - 1]) && $tokens[$index - 1][0] === T_FUNCTION;
    }

    /**
     * Tokens of each top-level argument of a call, starting right after its opening parenthesis.
     *
     * @return array[]
     */
    private function splitArguments(array $tokens, int $start): array
    {
        $arguments = [[]];
        $depth = 0;

        for ($i = $start, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;

            if (in_array($text, ['(', '[', '{'], true) || (is_array($token) && $token[0] === T_CURLY_OPEN)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }

                $depth--;
            } elseif ($text === ',' && $depth === 0) {
                $arguments[] = [];

                continue;
            }

            $arguments[count($arguments) - 1][] = $token;
        }

        return $arguments;
    }

    /**
     * @return string[]
     */
    private function getSourceFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = [$root . '/comfino-payment-gateway.php'];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
