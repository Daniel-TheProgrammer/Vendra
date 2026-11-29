<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use Illuminate\Routing\Route;
use ReflectionMethod;

final class ControllerMethod
{
    /**
     * The controller method a route runs; __invoke for a single-action
     * controller, whose action method Laravel reports as the class name.
     */
    public static function of(Route $route): ?ReflectionMethod
    {
        $controller = $route->getControllerClass();

        if ($controller === null) {
            return null;
        }

        $method = $route->getActionMethod();

        return new ReflectionMethod($controller, $method === $controller ? '__invoke' : $method);
    }
}
