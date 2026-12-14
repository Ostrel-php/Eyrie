<?php

declare(strict_types=1);

namespace Eyrie\Expression;

enum Op
{
    case Eq;
    case Neq;
    case Lt;
    case Lte;
    case Gt;
    case Gte;
    case And;
    case Or;
    case Add;
    case Sub;
    case Mul;
    case Div;
    case Mod;
    case Concat;
    case Coalesce;
}
