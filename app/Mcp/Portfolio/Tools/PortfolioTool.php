<?php

namespace App\Mcp\Portfolio\Tools;

use App\Mcp\Portfolio\Contract;
use App\Mcp\Portfolio\Input;
use App\Mcp\Portfolio\Portfolio;
use App\Mcp\Portfolio\PortfolioException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * One tool of the contract. Its name, description, annotations and input
 * schema come from the contract file; a subclass only works out the answer.
 * The result, or the error, goes out as structuredContent and as text.
 */
abstract class PortfolioTool extends Tool
{
    /**
     * @param  array<string, mixed>  $input  Checked against the input schema, with defaults filled in.
     * @return array<string, mixed>
     */
    abstract protected function answer(Portfolio $portfolio, array $input): array;

    final public function handle(Request $request): ResponseFactory
    {
        try {
            $input = Input::check(Contract::tool($this->name())->inputSchema, $request->all());

            return Response::structured($this->answer(Portfolio::current(), $input));
        } catch (PortfolioException $e) {
            return $this->failure($e);
        } catch (Throwable $e) {
            // Caught here because laravel/mcp would send the message, SQL and all, when debug is on.
            report($e);

            return $this->failure(PortfolioException::internal());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $tool = Contract::tool($this->name());

        return [
            'name' => $tool->name,
            'title' => $tool->title,
            'description' => $tool->description,
            'inputSchema' => $tool->inputSchema,
            'annotations' => $tool->annotations,
        ];
    }

    private function failure(PortfolioException $e): ResponseFactory
    {
        $error = $e->toArray();
        $text = json_encode($error, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return Response::make(Response::error($text))->withStructuredContent($error);
    }
}
