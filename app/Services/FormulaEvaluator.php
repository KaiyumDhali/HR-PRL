<?php

namespace App\Services;

use InvalidArgumentException;

/** Safe evaluator for pay-head formulas such as "{Basic Salary} * 0.1 + 500". No eval(). */
class FormulaEvaluator
{
    private array $tokens;

    private int $pos;

    public function evaluate(string $formula, array $vars): float
    {
        $expr = preg_replace_callback('/\{([^}]+)\}/', function ($m) use ($vars) {
            if (! array_key_exists($m[1], $vars)) {
                throw new InvalidArgumentException("Unknown variable {{$m[1]}}");
            }

            return '('.(float) $vars[$m[1]].')';
        }, $formula);

        preg_match_all('/\d+(?:\.\d+)?|\.\d+|[-+*\/()]|\S/', $expr, $m);
        $this->tokens = $m[0];
        $this->pos = 0;
        $value = $this->sum();
        if ($this->pos < count($this->tokens)) {
            throw new InvalidArgumentException('Invalid formula');
        }

        return round($value, 2);
    }

    public function isValid(string $formula, array $vars): bool
    {
        try {
            $this->evaluate($formula, $vars);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function sum(): float
    {
        $v = $this->product();
        while (in_array($this->peek(), ['+', '-'], true)) {
            $op = $this->tokens[$this->pos++];
            $r = $this->product();
            $v = $op === '+' ? $v + $r : $v - $r;
        }

        return $v;
    }

    private function product(): float
    {
        $v = $this->unary();
        while (in_array($this->peek(), ['*', '/'], true)) {
            $op = $this->tokens[$this->pos++];
            $r = $this->unary();
            if ($op === '/' && $r == 0) {
                throw new InvalidArgumentException('Division by zero');
            }
            $v = $op === '*' ? $v * $r : $v / $r;
        }

        return $v;
    }

    private function unary(): float
    {
        if ($this->peek() === '-') {
            $this->pos++;

            return -$this->unary();
        }
        if ($this->peek() === '(') {
            $this->pos++;
            $v = $this->sum();
            if ($this->peek() !== ')') {
                throw new InvalidArgumentException('Missing )');
            }
            $this->pos++;

            return $v;
        }
        $t = $this->peek();
        if ($t === null || ! is_numeric($t)) {
            throw new InvalidArgumentException('Invalid formula');
        }
        $this->pos++;

        return (float) $t;
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->pos] ?? null;
    }
}
