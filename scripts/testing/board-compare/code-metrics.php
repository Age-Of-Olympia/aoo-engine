<?php
// Per PHP function (and per file body for page scripts): lines and cyclomatic complexity;
// per file: lines, echo, SQL built by concatenation, superglobal reads.
//   php code-metrics.php <vendor/autoload.php> <folder>  -> one JSON object per line
require $argv[1];

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$finder = new NodeFinder();
$decision = static fn (Node $n): bool => $n instanceof Node\Stmt\If_ || $n instanceof Node\Stmt\ElseIf_
    || $n instanceof Node\Stmt\For_ || $n instanceof Node\Stmt\Foreach_ || $n instanceof Node\Stmt\While_
    || $n instanceof Node\Stmt\Do_ || ($n instanceof Node\Stmt\Case_ && $n->cond !== null) || $n instanceof Node\Stmt\Catch_
    || $n instanceof Node\Expr\BinaryOp\BooleanAnd || $n instanceof Node\Expr\BinaryOp\BooleanOr
    || $n instanceof Node\Expr\BinaryOp\LogicalAnd || $n instanceof Node\Expr\BinaryOp\LogicalOr
    || $n instanceof Node\Expr\Ternary || $n instanceof Node\Expr\BinaryOp\Coalesce
    || ($n instanceof Node\MatchArm && $n->conds !== null);

$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[2], FilesystemIterator::SKIP_DOTS));
foreach ($rii as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $code = file_get_contents($file->getPathname());
    $ast = $parser->parse($code);
    $loc = count(array_filter(explode("\n", $code), static fn (string $l): bool => trim($l) !== ''));
    $functions = $finder->find($ast, static fn (Node $n): bool => $n instanceof Node\FunctionLike && !$n instanceof Node\Expr\ArrowFunction && !$n instanceof Node\Expr\Closure);
    $inFunctions = 0;
    foreach ($functions as $f) {
        $lines = $f->getEndLine() - $f->getStartLine() + 1;
        $inFunctions += $lines;
        $cc = 1 + count($finder->find($f->getStmts() ?? [], $decision));
        echo json_encode(['file' => $file->getPathname(), 'fn' => $f instanceof Node\Stmt\ClassMethod || $f instanceof Node\Stmt\Function_ ? (string) $f->name : '{closure}', 'lines' => $lines, 'cc' => $cc]), "\n";
    }
    // Top-level code outside functions and classes (page scripts)
    $top = array_filter($ast, static fn (Node $n): bool => !$n instanceof Node\Stmt\ClassLike && !$n instanceof Node\Stmt\Function_
        && !$n instanceof Node\Stmt\Namespace_ && !$n instanceof Node\Stmt\Use_ && !$n instanceof Node\Stmt\InlineHTML && !$n instanceof Node\Stmt\Declare_);
    if ($top !== []) {
        $cc = 1 + count(array_filter($finder->find($top, $decision), static function (Node $d) use ($functions): bool {
            foreach ($functions as $f) {
                if ($d->getStartLine() >= $f->getStartLine() && $d->getEndLine() <= $f->getEndLine()) {
                    return false;
                }
            }
            return true;
        }));
        $lines = 0;
        foreach ($top as $n) {
            $lines += $n->getEndLine() - $n->getStartLine() + 1;
        }
        echo json_encode(['file' => $file->getPathname(), 'fn' => '{file body}', 'lines' => $lines, 'cc' => $cc]), "\n";
    }
    echo json_encode(['file' => $file->getPathname(), 'loc' => $loc, 'echo' => substr_count($code, 'echo '), 'sqlConcat' => preg_match_all('/(SELECT|UPDATE|INSERT|DELETE)[^;]*\'\s*\.\s*\$/s', $code), 'globals' => preg_match_all('/\$_(POST|GET|SESSION|COOKIE|REQUEST)\b/', $code)]), "\n";
}
