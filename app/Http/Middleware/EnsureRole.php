<?php
namespace App\Http\Middleware;
use Closure; use Illuminate\Http\Request; use Symfony\Component\HttpFoundation\Response;
class EnsureRole { public function handle(Request $request,Closure $next,string $role): Response { if(!$request->user())return redirect()->route('login'); abort_unless($request->user()->role===$role,403); return $next($request); } }
