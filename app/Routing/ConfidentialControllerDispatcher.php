<?php

namespace App\Routing;

use App\Services\ProductionExceptionResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;

class ConfidentialControllerDispatcher extends ControllerDispatcher
{
    public function dispatch(Route $route, $controller, $method)
    {
        return $this->container->make(ProductionExceptionResponse::class)->protectRouteAction(
            fn () => parent::dispatch($route, $controller, $method),
            $this->container->make(Request::class),
        );
    }
}
