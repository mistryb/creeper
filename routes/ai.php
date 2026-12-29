<?php

use App\Mcp\Portfolio\PortfolioServer;

/*
 * An optional, read-only MCP endpoint for the operator's own metrics. Every
 * call gets a 401 until PORTFOLIO_MCP_TOKEN is set. It has no session, CSRF
 * or login middleware; what it shows is in App\Mcp\AppPortfolio.
 */
PortfolioServer::mount('mcp/portfolio');
