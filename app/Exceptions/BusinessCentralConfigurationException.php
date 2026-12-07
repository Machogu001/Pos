<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use RuntimeException;

class BusinessCentralConfigurationException extends RuntimeException
{
    public function render(Request $request)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => 0,
                'integration' => 'business_central',
                'msg' => $this->getMessage(),
            ], 422);
        }

        return response()->view('business_central.setup_error', ['message' => $this->getMessage()], 422);
    }
}
