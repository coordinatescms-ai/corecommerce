<?php

declare(strict_types=1);

/**
 * Finds the places where `declare(strict_types=1)` would turn a quiet type conversion into a TypeError:
 * a value of the wrong scalar type (a string from the database for an int, null for a string...) passed to a function
 * or method, returned from a function with a return type, or assigned to a typed property.
 *
 * Developer tool (needs nikic/php-parser from require-dev). Types are guessed from literals, casts, declared parameter
 * types and the signatures of PHP functions; a value of an unknown type ("mixed") is reported, because it is exactly
 * the case that breaks: a row from PDO is mixed. Method calls are checked only when the method name is unique in the project.
 *
 *   php scripts/strict_types_audit.php <dir> [<dir>...]            report
 *   php scripts/strict_types_audit.php --index=src,plugins <dir>   where to look for method signatures (default: the project)
 */

require __DIR__ . '/../vendor/autoload.php';

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

$args = array_slice($argv, 1);
$dirs = array_values(array_filter($args, static fn(string $a): bool => !str_starts_with($a, '--')));
$root = dirname(__DIR__);
$parser = (new ParserFactory())->createForNewestSupportedVersion();

/** @return list<string> */
function phpFiles(string $dir): array
{
    $out = [];

    if (is_file($dir)) {
        return [$dir];
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile() && $f->getExtension() === 'php') {
            $out[] = $f->getPathname();
        }
    }

    sort($out);

    return $out;
}

function parseFile(PhpParser\Parser $parser, string $file): array
{
    try {
        $ast = $parser->parse((string) file_get_contents($file)) ?? [];
    } catch (Throwable) {
        return [];
    }

    $t = new NodeTraverser();
    $t->addVisitor(new NameResolver());

    return $t->traverse($ast);
}

/** Scalar part of a declared type: list of 'int','float','string','bool','null','array','mixed','other' */
function typeSet(?Node $type): ?array
{
    if ($type === null) {
        return null;
    }

    if ($type instanceof Node\NullableType) {
        return array_merge(typeSet($type->type) ?? ['other'], ['null']);
    }

    if ($type instanceof Node\UnionType) {
        $all = [];

        foreach ($type->types as $t) {
            $all = array_merge($all, typeSet($t) ?? ['other']);
        }

        return array_values(array_unique($all));
    }

    if ($type instanceof Node\Identifier) {
        return match (strtolower($type->name)) {
            'int' => ['int'], 'float' => ['float'], 'string' => ['string'], 'bool' => ['bool'], 'false' => ['bool'], 'true' => ['bool'],
            'null' => ['null'], 'array' => ['array'], 'mixed' => ['mixed'], 'void', 'never' => ['void'],
            default => ['other'],
        };
    }

    return ['other'];
}

function reflType(?ReflectionType $t): ?array
{
    if ($t === null) {
        return null;
    }

    if ($t instanceof ReflectionNamedType) {
        $n = strtolower($t->getName());
        $set = match ($n) { 'int' => ['int'], 'float' => ['float'], 'string' => ['string'], 'bool', 'false', 'true' => ['bool'], 'array' => ['array'], 'mixed' => ['mixed'], 'void', 'never' => ['void'], 'null' => ['null'], default => ['other'] };

        return $t->allowsNull() && $n !== 'mixed' && $n !== 'null' ? array_merge($set, ['null']) : $set;
    }

    $all = [];

    foreach ($t instanceof ReflectionUnionType ? $t->getTypes() : [] as $part) {
        $all = array_merge($all, reflType($part) ?? ['other']);
    }

    return $all === [] ? ['other'] : array_values(array_unique($all));
}

/** Names of methods of PHP's own classes (execute, prepare, fetch...): a project method with the same name must not be mixed up with them. */
$internalMethods = [];

foreach (array_merge(get_declared_classes(), get_declared_interfaces()) as $c) {
    $r = new ReflectionClass($c);

    if ($r->isInternal()) {
        foreach ($r->getMethods() as $m) {
            $internalMethods[strtolower($m->getName())] = true;
        }
    }
}

// ---- index of user method / function / constructor signatures ----
$index = [];   // method name => list of [file, class, params(list of [name, typeSet, variadic])]
$props = [];   // class => property => typeSet
$finder = new NodeFinder();

foreach ([$root . '/src', $root . '/packages/framework/src', $root . '/modules', $root . '/plugins'] as $d) {
    foreach (is_dir($d) ? phpFiles($d) : [] as $file) {
        foreach ($finder->findInstanceOf(parseFile($parser, $file), Node\Stmt\ClassLike::class) as $class) {
            $cname = isset($class->namespacedName) ? $class->namespacedName->toString() : (string) ($class->name ?? '');

            foreach ($class->getMethods() as $m) {
                $params = [];

                foreach ($m->params as $p) {
                    $params[] = [$p->var instanceof Node\Expr\Variable ? (string) $p->var->name : '?', typeSet($p->type), $p->variadic];

                    if ($p->flags !== 0 && $p->type !== null && $p->var instanceof Node\Expr\Variable) {
                        $props[$cname][(string) $p->var->name] = typeSet($p->type);
                    }
                }

                $index[strtolower($m->name->toString())][] = [$file, $cname, $params, typeSet($m->returnType)];
            }

            foreach ($class->getProperties() as $prop) {
                foreach ($prop->props as $pp) {
                    $props[$cname][$pp->name->toString()] = typeSet($prop->type);
                }
            }
        }
    }
}

function compatible(array $actual, ?array $declared): bool
{
    if ($declared === null || in_array('mixed', $declared, true) || in_array('other', $declared, true)) {
        return true;
    }

    // only scalars are converted in the quiet mode; an array or an object is accepted or refused the same way in both
    if (array_intersect($declared, ['int', 'float', 'string', 'bool']) === []) {
        return true;
    }

    foreach ($actual as $a) {
        if ($a === 'unknown') {
            return false;
        }

        $ok = in_array($a, $declared, true) || ($a === 'int' && in_array('float', $declared, true)) || $a === 'array' && in_array('array', $declared, true)
            || $a === 'other' || ($a === 'array' && in_array('iterable', $declared, true));

        if (!$ok) {
            return false;
        }
    }

    return true;
}

final class Env
{
    /** @var array<string,list<string>> */
    public array $vars = [];
    public ?array $returns = null;
    public string $class = '';
}

/** Guessed type set of an expression; ['unknown'] when it cannot be told. */
function typeOf(Node\Expr $e, Env $env): array
{
    global $props;

    switch (true) {
        case $e instanceof Node\Scalar\LNumber: return ['int'];
        case $e instanceof Node\Scalar\DNumber: return ['float'];
        case $e instanceof Node\Scalar\String_ || $e instanceof Node\Scalar\Encapsed || $e instanceof Node\Scalar\MagicConst: return $e instanceof Node\Scalar\MagicConst\Line ? ['int'] : ['string'];
        case $e instanceof Node\Expr\Cast\Int_: return ['int'];
        case $e instanceof Node\Expr\Cast\Double: return ['float'];
        case $e instanceof Node\Expr\Cast\String_: return ['string'];
        case $e instanceof Node\Expr\Cast\Bool_: return ['bool'];
        case $e instanceof Node\Expr\Cast\Array_: return ['array'];
        case $e instanceof Node\Expr\Array_: return ['array'];
        case $e instanceof Node\Expr\ConstFetch:
            return match (strtolower($e->name->toString())) { 'true', 'false' => ['bool'], 'null' => ['null'], 'php_int_max', 'php_int_min', 'php_eol' => strtolower($e->name->toString()) === 'php_eol' ? ['string'] : ['int'], 'e_all', 'e_warning', 'e_notice', 'e_user_error', 'e_user_warning', 'e_user_notice', 'e_deprecated', 'e_user_deprecated' => ['int'], default => defined($e->name->toString()) || defined($e->name->getLast()) ? [valueType(constant(defined($e->name->toString()) ? $e->name->toString() : $e->name->getLast()))] : ['unknown'] };
        case $e instanceof Node\Expr\ClassConstFetch:
            if ($e->class instanceof Node\Name && $e->name instanceof Node\Identifier && strtolower($e->name->toString()) !== 'class') {
                $cls = $e->class->toString();
                $cls = in_array(strtolower($cls), ['self', 'static'], true) ? $env->class : $cls;

                try {
                    if ($cls !== '' && defined($cls . '::' . $e->name->toString())) {
                        return [valueType(constant($cls . '::' . $e->name->toString()))];
                    }
                } catch (Throwable) {
                }
            } elseif ($e->name instanceof Node\Identifier && strtolower($e->name->toString()) === 'class') {
                return ['string'];
            }

            return ['unknown'];
        case $e instanceof Node\Expr\BinaryOp\Concat: return ['string'];
        case $e instanceof Node\Expr\BinaryOp\Mod: return ['int'];
        case $e instanceof Node\Expr\BinaryOp\BitwiseOr || $e instanceof Node\Expr\BinaryOp\BitwiseAnd || $e instanceof Node\Expr\BinaryOp\BitwiseXor || $e instanceof Node\Expr\BinaryOp\ShiftLeft || $e instanceof Node\Expr\BinaryOp\ShiftRight:
            return typeOf($e->left, $env) === ['int'] && typeOf($e->right, $env) === ['int'] ? ['int'] : ['unknown'];
        case $e instanceof Node\Expr\BinaryOp\Spaceship: return ['int'];
        case $e instanceof Node\Expr\Print_: return ['int'];
        case $e instanceof Node\Expr\BinaryOp\Plus || $e instanceof Node\Expr\BinaryOp\Minus || $e instanceof Node\Expr\BinaryOp\Mul || $e instanceof Node\Expr\BinaryOp\Div:
            $l = typeOf($e->left, $env);
            $r = typeOf($e->right, $env);

            if ($l === ['int'] && $r === ['int']) {
                return $e instanceof Node\Expr\BinaryOp\Div ? ['int', 'float'] : ['int'];
            }

            return in_array('float', array_merge($l, $r), true) && !in_array('unknown', array_merge($l, $r), true) ? ['float'] : ['unknown'];
        case $e instanceof Node\Expr\BinaryOp\BooleanAnd || $e instanceof Node\Expr\BinaryOp\BooleanOr || $e instanceof Node\Expr\BinaryOp\Equal || $e instanceof Node\Expr\BinaryOp\NotEqual || $e instanceof Node\Expr\BinaryOp\Identical || $e instanceof Node\Expr\BinaryOp\NotIdentical || $e instanceof Node\Expr\BinaryOp\Smaller || $e instanceof Node\Expr\BinaryOp\SmallerOrEqual || $e instanceof Node\Expr\BinaryOp\Greater || $e instanceof Node\Expr\BinaryOp\GreaterOrEqual || $e instanceof Node\Expr\BooleanNot || $e instanceof Node\Expr\Isset_ || $e instanceof Node\Expr\Empty_ || $e instanceof Node\Expr\Instanceof_:
            return ['bool'];
        case $e instanceof Node\Expr\Variable:
            if (is_string($e->name)) {
                if ($e->name === 'this') {
                    return ['other'];
                }

                return $env->vars[$e->name] ?? ['unknown'];
            }

            return ['unknown'];
        case $e instanceof Node\Expr\Ternary:
            $a = $e->if === null ? typeOf($e->cond, $env) : typeOf($e->if, $env);
            $b = typeOf($e->else, $env);

            return array_values(array_unique(array_merge($a, $b)));
        case $e instanceof Node\Expr\BinaryOp\Coalesce:
            return array_values(array_unique(array_merge(typeOf($e->left, $env), typeOf($e->right, $env))));
        case $e instanceof Node\Expr\PropertyFetch:
            if ($e->var instanceof Node\Expr\Variable && $e->var->name === 'this' && $e->name instanceof Node\Identifier) {
                $t = $props[$env->class][$e->name->toString()] ?? null;

                return $t === null ? ['unknown'] : $t;
            }

            return ['unknown'];
        case $e instanceof Node\Expr\StaticPropertyFetch:
            if ($e->class instanceof Node\Name && $e->name instanceof Node\VarLikeIdentifier) {
                $cls = in_array(strtolower($e->class->toString()), ['self', 'static'], true) ? $env->class : $e->class->toString();
                $t = $props[$cls][$e->name->toString()] ?? null;

                return $t === null || in_array('mixed', $t, true) ? ['unknown'] : $t;
            }

            return ['unknown'];
        case $e instanceof Node\Expr\New_ || $e instanceof Node\Expr\Closure || $e instanceof Node\Expr\ArrowFunction: return ['other'];
        case $e instanceof Node\Expr\FuncCall && $e->name instanceof Node\Name:
            $n = $e->name->toString();
            $short = $e->name->getLast();

            foreach ([$n, $short] as $cand) {
                if (function_exists($cand)) {
                    try {
                        $rt = reflType((new ReflectionFunction($cand))->getReturnType());
                    } catch (Throwable) {
                        $rt = null;
                    }

                    if ($rt === null || in_array('mixed', $rt, true)) {
                        return ['unknown'];
                    }

                    return $rt;
                }
            }

            return ['unknown'];
        case $e instanceof Node\Expr\Assign: return typeOf($e->expr, $env);
        case $e instanceof Node\Expr\UnaryMinus || $e instanceof Node\Expr\UnaryPlus: return typeOf($e->expr, $env) === ['int'] ? ['int'] : ['unknown'];
        case $e instanceof Node\Expr\StaticCall || $e instanceof Node\Expr\MethodCall || $e instanceof Node\Expr\NullsafeMethodCall:
            global $index;

            if ($e->name instanceof Node\Identifier) {
                $defs = methodDefs($e, $env);
                $rt = count($defs) === 1 ? ($defs[0][3] ?? null) : null;

                if ($rt !== null && !in_array('mixed', $rt, true) && !in_array('other', $rt, true) && !in_array('void', $rt, true)) {
                    return $e instanceof Node\Expr\NullsafeMethodCall ? array_merge($rt, ['null']) : $rt;
                }
            }

            return ['unknown'];
        case $e instanceof Node\Expr\Match_:
            $all = [];

            foreach ($e->arms as $arm) {
                $all = array_merge($all, typeOf($arm->body, $env));
            }

            return array_values(array_unique($all));
    }

    return ['unknown'];
}

/** Definitions of a method that a call can reach: the own class for $this/self/static, otherwise the unique one in the project. */
function methodDefs(Node $call, Env $env): array
{
    global $index, $internalMethods;
    $name = strtolower($call->name->toString());
    $isOwn = ($call instanceof Node\Expr\MethodCall && $call->var instanceof Node\Expr\Variable && $call->var->name === 'this')
        || ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && in_array(strtolower($call->class->toString()), ['self', 'static'], true));

    if ($isOwn) {
        return array_values(array_filter($index[$name] ?? [], static fn(array $d): bool => $d[1] === $env->class));
    }

    if ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name) {
        $cls = $call->class->toString();
        $own = array_values(array_filter($index[$name] ?? [], static fn(array $d): bool => $d[1] === $cls));

        if ($own !== []) {
            return $own;
        }
    }

    if (isset($internalMethods[$name])) {
        return [];
    }

    $defs = $index[$name] ?? [];

    return count($defs) === 1 ? $defs : [];
}

function valueType(mixed $v): string
{
    return match (true) { is_int($v) => 'int', is_float($v) => 'float', is_string($v) => 'string', is_bool($v) => 'bool', is_array($v) => 'array', $v === null => 'null', default => 'unknown' };
}

function describe(array $t): string
{
    return implode('|', $t);
}

$report = [];

foreach (array_merge(...array_map('phpFiles', $dirs)) as $file) {
    $ast = parseFile($parser, $file);
    $rel = ltrim(str_replace($root, '', $file), '/');

    // function-like nodes get their own variable environment (parameters and simple assignments)
    $walk = function (array $nodes, ?string $class) use (&$walk, $rel, &$report, $finder): void {
        foreach ($nodes as $n) {
            if (!$n instanceof Node) {
                continue;
            }

            if ($n instanceof Node\Stmt\ClassLike) {
                $cname = isset($n->namespacedName) ? $n->namespacedName->toString() : '';
                $walk($n->stmts, $cname);
                continue;
            }

            if ($n instanceof Node\FunctionLike && $n->getStmts() !== null) {
                $env = new Env();
                $env->class = $class ?? '';
                $env->returns = $n->getReturnType() !== null ? typeSet($n->getReturnType()) : null;

                foreach ($n->getParams() as $p) {
                    if ($p->var instanceof Node\Expr\Variable && is_string($p->var->name)) {
                        $env->vars[$p->var->name] = typeSet($p->type) === null ? ['unknown'] : (in_array('mixed', typeSet($p->type), true) ? ['unknown'] : typeSet($p->type));

                        if ($p->default instanceof Node\Expr && typeSet($p->type) === null) {
                            $env->vars[$p->var->name] = ['unknown'];
                        }
                    }
                }

                check($n->getStmts(), $env, $rel, $report);
                // nested closures / functions: walk again for their own scopes
                $inner = $finder->find($n->getStmts(), static fn(Node $x): bool => $x instanceof Node\Expr\Closure || $x instanceof Node\Expr\ArrowFunction);
                $walk($inner, $class);
                continue;
            }

            foreach ($n->getSubNodeNames() as $name) {
                $sub = $n->$name;
                $walk(is_array($sub) ? $sub : [$sub], $class);
            }
        }
    };
    $walk($ast, null);
}

function check(array $stmts, Env $env, string $rel, array &$report): void
{
    global $index;

    $t = new NodeTraverser();
    $t->addVisitor(new class ($env, $rel, $report, $index) extends PhpParser\NodeVisitorAbstract {
        public function __construct(private Env $env, private string $rel, private array &$report, private array $index) {}

        public function enterNode(Node $n)
        {
            // nested function scopes are checked on their own
            if ($n instanceof Node\Expr\Closure || $n instanceof Node\Expr\ArrowFunction || $n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassLike) {
                return NodeTraverser::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }

            if ($n instanceof Node\Expr\Assign && $n->var instanceof Node\Expr\Variable && is_string($n->var->name)) {
                $new = typeOf($n->expr, $this->env);
                $old = $this->env->vars[$n->var->name] ?? null;
                // a variable assigned in several places gets the union (flow is not followed)
                $this->env->vars[$n->var->name] = $old === null ? $new : array_values(array_unique(array_merge($old, $new)));
            }

            if ($n instanceof Node\Expr\AssignOp && $n->var instanceof Node\Expr\Variable && is_string($n->var->name)) {
                $old = $this->env->vars[$n->var->name] ?? ['unknown'];
                $this->env->vars[$n->var->name] = $n instanceof Node\Expr\AssignOp\Concat ? ['string'] : (in_array($n::class, [Node\Expr\AssignOp\Plus::class, Node\Expr\AssignOp\Minus::class, Node\Expr\AssignOp\Mul::class], true) && $old === ['int'] ? ['int'] : ['unknown']);
            }

            if ($n instanceof Node\Stmt\Foreach_) {
                foreach ([$n->valueVar, $n->keyVar] as $v) {
                    if ($v instanceof Node\Expr\Variable && is_string($v->name)) {
                        $this->env->vars[$v->name] = ['unknown'];
                    }
                }
            }

            if ($n instanceof Node\Stmt\Catch_ && $n->var !== null && is_string($n->var->name)) {
                $this->env->vars[$n->var->name] = ['other'];
            }

            if ($n instanceof Node\Stmt\Return_ && $n->expr !== null && $this->env->returns !== null) {
                $actual = typeOf($n->expr, $this->env);

                if (!compatible($actual, $this->env->returns)) {
                    $this->add($n, 'return ' . describe($actual) . ' from a function returning ' . describe($this->env->returns));
                }
            }

            if ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name) {
                $this->checkInternal($n);
            }

            if (($n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall || $n instanceof Node\Expr\StaticCall) && $n->name instanceof Node\Identifier) {
                $this->checkUser($n);
            }

            if ($n instanceof Node\Expr\Assign && $n->var instanceof Node\Expr\PropertyFetch && $n->var->var instanceof Node\Expr\Variable && $n->var->var->name === 'this' && $n->var->name instanceof Node\Identifier) {
                global $props;
                $declared = $props[$this->env->class][$n->var->name->toString()] ?? null;
                $actual = typeOf($n->expr, $this->env);

                if ($declared !== null && !compatible($actual, $declared)) {
                    $this->add($n, '$this->' . $n->var->name->toString() . ' (' . describe($declared) . ') gets ' . describe($actual));
                }
            }

            return null;
        }

        private function checkInternal(Node\Expr\FuncCall $n): void
        {
            $name = null;

            foreach ([$n->name->toString(), $n->name->getLast()] as $cand) {
                if (function_exists($cand)) {
                    $name = $cand;
                    break;
                }
            }

            if ($name === null) {
                return;
            }

            try {
                $ref = new ReflectionFunction($name);
            } catch (Throwable) {
                return;
            }

            if (!$ref->isInternal() || $n->isFirstClassCallable()) {
                return;
            }

            $params = $ref->getParameters();

            foreach ($n->args as $i => $arg) {
                if (!$arg instanceof Node\Arg || $arg->unpack) {
                    continue;
                }

                $p = $arg->name !== null ? null : ($params[$i] ?? (end($params) && end($params)->isVariadic() ? end($params) : null));

                if ($arg->name !== null) {
                    foreach ($params as $cand) {
                        if ($cand->getName() === $arg->name->toString()) {
                            $p = $cand;
                        }
                    }
                }

                if ($p === null) {
                    continue;
                }

                $declared = reflType($p->getType());
                $actual = typeOf($arg->value, $this->env);

                if (!compatible($actual, $declared)) {
                    $this->add($n, $name . '() argument ' . ($i + 1) . ' ($' . $p->getName() . ': ' . describe($declared ?? ['?']) . ') gets ' . describe($actual));
                }
            }
        }

        private function checkUser(Node $n): void
        {
            $defs = methodDefs($n, $this->env);

            if (count($defs) !== 1) {
                return;
            }

            $params = $defs[0][2];

            foreach ($n->args as $i => $arg) {
                if (!$arg instanceof Node\Arg || $arg->unpack || $arg->name !== null) {
                    continue;
                }

                $p = $params[$i] ?? (($last = end($params)) && $last[2] ? $last : null);

                if ($p === null) {
                    continue;
                }

                $actual = typeOf($arg->value, $this->env);

                if (!compatible($actual, $p[1])) {
                    $this->add($n, $n->name->toString() . '() argument ' . ($i + 1) . ' ($' . $p[0] . ': ' . describe($p[1] ?? ['?']) . ') gets ' . describe($actual) . ' [' . basename($defs[0][0]) . ']');
                }
            }
        }

        private function add(Node $n, string $msg): void
        {
            $this->report[] = $this->rel . ':' . $n->getStartLine() . ': ' . $msg;
        }
    });
    $t->traverse($stmts);
}

foreach ($report as $line) {
    echo $line, "\n";
}

fwrite(STDERR, count($report) . " place(s) to check\n");
exit($report === [] ? 0 : 1);
