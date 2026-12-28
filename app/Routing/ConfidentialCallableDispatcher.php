<?php

namespace App\Routing;

use App\Services\ProductionExceptionResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\CallableDispatcher;
use Illuminate\Routing\Route;

class ConfidentialCallableDispatcher extends CallableDispatcher
{
    public function dispatch(Route $route, $callable)
    {
        return $this->container->make(ProductionExceptionResponse::class)->protectRouteAction(
            fn () => parent::dispatch($route, $callable),
            $this->container->make(Request::class),
        );
    }
}
