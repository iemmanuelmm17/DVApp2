<?php
/**
 * Routes a call state + input to the right flow handler.
 */
declare(strict_types=1);

namespace App;

use App\Flow\CustomerFlow;
use App\Flow\MainFlow;
use App\Flow\PromoFlow;
use App\Flow\QuoteFlow;
use App\Flow\SignupFlow;
use App\Flow\TermsFlow;

final class Router
{
    public static function dispatch(array &$state, Input $input): string
    {
        $flow = (string)($state['flow'] ?? 'main');
        Log::info(sprintf(
            'flow=%s step=%s input=%s',
            $flow,
            (string)($state['step'] ?? '?'),
            $input->isNone() ? 'none' : ($input->isSpeech() ? 'speech' : 'dtmf')
        ));

        return match ($flow) {
            'customer' => CustomerFlow::handle($state, $input),
            'signup' => SignupFlow::handle($state, $input),
            'quote' => QuoteFlow::handle($state, $input),
            'promo' => PromoFlow::handle($state, $input),
            'terms' => TermsFlow::handle($state, $input),
            default => MainFlow::handle($state, $input),
        };
    }
}
