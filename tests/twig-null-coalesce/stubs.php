<?php

// Stand-ins for Craft elements and element queries; every query call is counted per query object.

final class Q
{
    /** @var list<Q> */
    public static array $registry = [];

    public int $n = 0;

    public function __construct(public mixed $ret = null)
    {
        self::$registry[] = $this;
    }

    public function one()
    {
        $this->n++;

        return $this->ret;
    }

    public function all()
    {
        $this->n++;

        return $this->ret ?? [];
    }

    public function ids()
    {
        $this->n++;

        return array_keys($this->ret ?? []);
    }

    public function collect()
    {
        $this->n++;

        return $this->ret ?? [];
    }

    public function nth($i)
    {
        $this->n++;

        return $this->ret;
    }

    public function count()
    {
        $this->n++;

        return is_array($this->ret) ? count($this->ret) : ($this->ret === null ? 0 : 1);
    }

    public function exists()
    {
        $this->n++;

        return $this->ret !== null && $this->ret !== [];
    }

    public function eagerly()
    {
        return $this;
    }

    public function relatedTo($x)
    {
        return $this;
    }

    public function section($x)
    {
        return $this;
    }
}

/** An element with fields; methods return the field too. */
final class E
{
    public function __construct(public array $p = []) {}

    public function __isset($n)
    {
        return array_key_exists($n, $this->p);
    }

    public function __get($n)
    {
        return $this->p[$n];
    }

    public function __call($n, $args)
    {
        return $this->p[$n] ?? null;
    }

    public function getUrl($transform = '')
    {
        return ($this->p['url'] ?? 'U').$transform;
    }

    public function __toString(): string
    {
        return (string) ($this->p['title'] ?? 'E');
    }
}

function e(array $p = []): E
{
    return new E($p);
}
function q(mixed $ret = null): Q
{
    return new Q($ret);
}

/** Like a Yii component / Craft element: unknown methods and properties throw. */
class Y
{
    public function __construct(public array $p = []) {}

    public function __isset($n)
    {
        return array_key_exists($n, $this->p);
    }

    public function __get($n)
    {
        if (! array_key_exists($n, $this->p)) {
            throw new YUnknownProperty("Getting unknown property: $n");
        }

        return $this->p[$n];
    }

    public function __call($n, $args)
    {
        if (array_key_exists($n, $this->p)) {
            return $this->p[$n];
        } throw new YUnknownMethod("Calling unknown method: $n()");
    }

    public function __toString(): string
    {
        return (string) ($this->p['title'] ?? 'Y');
    }
}
class YUnknownMethod extends BadMethodCallException {}
class YUnknownProperty extends Exception {}
function y(array $p = []): Y
{
    return new Y($p);
}
/** craft variable */
class Craft
{
    public function __construct(public array $p = []) {}

    public function __isset($n)
    {
        return isset($this->p[$n]);
    }

    public function __get($n)
    {
        return $this->p[$n];
    }

    public function __call($n, $a)
    {
        return $this->p[$n] ?? null;
    }
}
