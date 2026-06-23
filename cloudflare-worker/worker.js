/**
 * Cloudflare Worker for TSE Content Generator
 *
 * Provides three image generation routes:
 * 1. /generate - Cloudflare Workers AI (FLUX.1 Schnell or SDXL)
 * 2. /proxy-pollinations - Pollinations.ai (free, no auth)
 * 3. /proxy-fal - fal.ai proxy for FLUX Pro
 *
 * Environment variables:
 * - FAL_API_KEY (for /proxy-fal route)
 * - POLLINATIONS_API_KEY (optional, for /proxy-pollinations and /proxy-puter)
 */

const CORS_HEADERS = {
    'Access-Control-Allow-Origin': '*',
    'Access-Control-Allow-Methods': 'POST, GET, OPTIONS',
    'Access-Control-Allow-Headers': 'Content-Type, Authorization',
};

/**
 * Handle CORS preflight requests
 */
function handleOptions() {
    return new Response(null, {
        status: 204,
        headers: CORS_HEADERS,
    });
}

/**
 * Create JSON error response
 */
function errorResponse(message, status = 500) {
    return new Response(
        JSON.stringify({ error: message }),
        {
            status,
            headers: {
                ...CORS_HEADERS,
                'Content-Type': 'application/json',
            },
        }
    );
}

/**
 * Route 1: /generate - Cloudflare Workers AI
 *
 * Available models:
 * - flux: @cf/black-forest-labs/flux-1-schnell (FLUX.1 Schnell - best quality)
 * - sdxl: @cf/stabilityai/stable-diffusion-xl-base-1.0
 * - lightning: @cf/bytedance/stable-diffusion-xl-lightning (fastest)
 *
 * @param {Request} request
 * @param {Object} env - Environment bindings (AI)
 */
async function handleGenerate(request, env) {
    try {
        // Check if AI binding exists
        if (!env.AI) {
            return errorResponse('AI binding not configured. Add Workers AI binding in Cloudflare dashboard.', 500);
        }

        const url = new URL(request.url);
        const modelParam = url.searchParams.get('model') || 'flux';

        // Available models on Cloudflare Workers AI
        const modelMap = {
            'flux': '@cf/black-forest-labs/flux-1-schnell',
            'sdxl': '@cf/stabilityai/stable-diffusion-xl-base-1.0',
            'lightning': '@cf/bytedance/stable-diffusion-xl-lightning',
            'dreamshaper': '@cf/lykon/dreamshaper-8-lcm',
            // Legacy aliases
            '9b': '@cf/black-forest-labs/flux-1-schnell',
            '4b': '@cf/bytedance/stable-diffusion-xl-lightning',
        };

        const model = modelMap[modelParam] || modelMap['flux'];

        const body = await request.json();
        const prompt = body.prompt;

        if (!prompt) {
            return errorResponse('Missing prompt parameter', 400);
        }

        console.log(`Generating image with model: ${model}, prompt: ${prompt.substring(0, 50)}...`);

        // Call Cloudflare Workers AI
        const result = await env.AI.run(model, { prompt });

        // Debug: log what we got
        console.log('AI result type:', typeof result);
        console.log('AI result constructor:', result?.constructor?.name);
        console.log('AI result keys:', result && typeof result === 'object' ? Object.keys(result) : 'N/A');

        // Workers AI text-to-image models return different formats depending on model:
        // - FLUX/SDXL: ReadableStream of PNG bytes
        // - Some models: { image: "base64..." } object

        // Check if result is a ReadableStream
        if (result instanceof ReadableStream) {
            console.log('Result is ReadableStream - returning directly');
            return new Response(result, {
                headers: {
                    ...CORS_HEADERS,
                    'Content-Type': 'image/png',
                },
            });
        }

        // Check if result is Uint8Array
        if (result instanceof Uint8Array) {
            console.log('Result is Uint8Array, length:', result.length);
            return new Response(result, {
                headers: {
                    ...CORS_HEADERS,
                    'Content-Type': 'image/png',
                },
            });
        }

        // Check if result is ArrayBuffer
        if (result instanceof ArrayBuffer) {
            console.log('Result is ArrayBuffer, length:', result.byteLength);
            return new Response(result, {
                headers: {
                    ...CORS_HEADERS,
                    'Content-Type': 'image/png',
                },
            });
        }

        // Check if result is an object with base64 image
        if (result && typeof result === 'object' && result.image) {
            console.log('Result has .image property, length:', result.image.length);
            // Result is { image: "base64..." } - decode and return as binary
            const binaryString = atob(result.image);
            const bytes = new Uint8Array(binaryString.length);
            for (let i = 0; i < binaryString.length; i++) {
                bytes[i] = binaryString.charCodeAt(i);
            }
            console.log('Decoded to', bytes.length, 'bytes');
            return new Response(bytes, {
                headers: {
                    ...CORS_HEADERS,
                    'Content-Type': 'image/png',
                },
            });
        }

        // Unknown format - return diagnostic info
        const diagnosticInfo = {
            error: 'Unexpected AI response format',
            resultType: typeof result,
            constructorName: result?.constructor?.name || 'unknown',
            keys: result && typeof result === 'object' ? Object.keys(result) : [],
            preview: String(result).substring(0, 100),
        };
        console.error('Unknown result format:', diagnosticInfo);
        return new Response(JSON.stringify(diagnosticInfo), {
            status: 500,
            headers: {
                ...CORS_HEADERS,
                'Content-Type': 'application/json',
            },
        });

    } catch (e) {
        console.error('Generate error:', e);
        return errorResponse(`${e.message || 'Image generation failed'}`, 500);
    }
}

/**
 * Route 2: /proxy-pollinations - Pollinations.ai
 *
 * Image generation via Pollinations.ai (gen.pollinations.ai).
 * Supports optional POLLINATIONS_API_KEY env variable for authenticated access.
 *
 * @param {Request} request
 * @param {Object} env - Environment bindings (optional POLLINATIONS_API_KEY)
 */
async function handleProxyPollinations(request, env) {
    try {
        const body = await request.json();
        let prompt = body.prompt;

        if (!prompt) {
            return errorResponse('Missing prompt parameter', 400);
        }

        // Keep original prompt but clean up whitespace
        prompt = prompt.trim();
        if (prompt.length < 3) {
            prompt = 'beautiful landscape, high quality, detailed';
        }

        const apiKey = env.POLLINATIONS_API_KEY || '';

        // Models to try in order (flux is default and most reliable)
        const models = ['flux', 'turbo'];

        let imageData = null;
        let contentType = 'image/jpeg';
        let lastError = '';

        for (const model of models) {
            // Build URL with new gen.pollinations.ai endpoint
            let imageUrl = `https://gen.pollinations.ai/image/${encodeURIComponent(prompt)}?model=${model}`;
            if (apiKey) {
                imageUrl += `&key=${encodeURIComponent(apiKey)}`;
            }

            console.log(`Trying Pollinations (${model}): ${imageUrl.substring(0, 120)}...`);

            try {
                const headers = {
                    'Accept': 'image/*,*/*;q=0.8',
                };

                // Add auth header if key is available
                if (apiKey) {
                    headers['Authorization'] = `Bearer ${apiKey}`;
                }

                const response = await fetch(imageUrl, { headers });

                if (!response.ok) {
                    lastError = `HTTP ${response.status}`;
                    console.log(`Pollinations (${model}) returned ${response.status}`);
                    continue;
                }

                const respContentType = response.headers.get('content-type') || '';

                // Check if we got HTML instead of image
                if (respContentType.includes('text/html')) {
                    lastError = 'Received HTML instead of image';
                    console.log(`Pollinations (${model}) returned HTML, trying next...`);
                    continue;
                }

                imageData = await response.arrayBuffer();
                contentType = respContentType || 'image/jpeg';

                // Verify it's actually image data (check magic bytes)
                const header = new Uint8Array(imageData.slice(0, 4));
                const isPng = header[0] === 0x89 && header[1] === 0x50;
                const isJpeg = header[0] === 0xFF && header[1] === 0xD8;
                const isWebp = header[0] === 0x52 && header[1] === 0x49;
                const isGif = header[0] === 0x47 && header[1] === 0x49;

                if (!isPng && !isJpeg && !isWebp && !isGif) {
                    const text = new TextDecoder().decode(imageData.slice(0, 200));
                    console.log(`Pollinations (${model}) not an image:`, text.substring(0, 80));
                    lastError = `Response is not an image (${model})`;
                    imageData = null;
                    continue;
                }

                console.log(`Got valid image from Pollinations (${model}): ${imageData.byteLength} bytes`);
                break;

            } catch (fetchError) {
                lastError = fetchError.message;
                console.log(`Fetch error (${model}): ${fetchError.message}`);
            }
        }

        if (!imageData || imageData.byteLength < 1000) {
            return errorResponse(`Pollinations failed: ${lastError}`, 502);
        }

        return new Response(imageData, {
            headers: {
                ...CORS_HEADERS,
                'Content-Type': contentType.includes('image') ? contentType : 'image/jpeg',
            },
        });

    } catch (e) {
        console.error('Pollinations proxy error:', e);
        return errorResponse(`Pollinations failed: ${e.message}`, 500);
    }
}

/**
 * Route 2b: /proxy-puter - Legacy alias for Pollinations
 */
async function handleProxyPuter(request, env) {
    return handleProxyPollinations(request, env);
}

/**
 * Route 3: /proxy-fal - fal.ai Proxy
 *
 * Proxies requests to fal.ai FLUX Pro API.
 * Requires FAL_API_KEY environment variable.
 *
 * @param {Request} request
 * @param {Object} env - Environment bindings (FAL_API_KEY)
 */
async function handleProxyFal(request, env) {
    try {
        const falApiKey = env.FAL_API_KEY;

        if (!falApiKey) {
            return errorResponse('FAL_API_KEY not configured in Worker secrets', 500);
        }

        const body = await request.json();

        // Default to FLUX Schnell if no specific endpoint requested (cheaper)
        const endpoint = body.endpoint || 'fal-ai/flux/schnell';
        delete body.endpoint;

        const falUrl = `https://fal.run/${endpoint}`;

        console.log(`Calling fal.ai: ${falUrl}`);

        // Forward request to fal.ai
        const response = await fetch(falUrl, {
            method: 'POST',
            headers: {
                'Authorization': `Key ${falApiKey}`,
                'Content-Type': 'application/json',
            },
            body: JSON.stringify(body),
        });

        // Forward the response directly
        const data = await response.json();

        return new Response(JSON.stringify(data), {
            status: response.status,
            headers: {
                ...CORS_HEADERS,
                'Content-Type': 'application/json',
            },
        });
    } catch (e) {
        console.error('fal.ai proxy error:', e);
        return errorResponse(e.message || 'fal.ai proxy failed');
    }
}

/**
 * Main request handler
 */
export default {
    async fetch(request, env, ctx) {
        // Handle CORS preflight
        if (request.method === 'OPTIONS') {
            return handleOptions();
        }

        const url = new URL(request.url);
        const path = url.pathname;

        // Route requests
        if (request.method === 'POST') {
            if (path === '/generate') {
                return handleGenerate(request, env);
            }
            if (path === '/proxy-pollinations') {
                return handleProxyPollinations(request, env);
            }
            if (path === '/proxy-puter') {
                return handleProxyPuter(request, env);
            }
            if (path === '/proxy-fal') {
                return handleProxyFal(request, env);
            }
        }

        // GET request to root - health check
        if (request.method === 'GET' && path === '/') {
            return new Response(
                JSON.stringify({
                    status: 'ok',
                    service: 'TSE Image Generation Worker',
                    routes: [
                        'POST /generate?model=flux|sdxl|lightning - Cloudflare Workers AI',
                        'POST /proxy-pollinations - Pollinations.ai (optional POLLINATIONS_API_KEY)',
                        'POST /proxy-puter - Alias for Pollinations',
                        'POST /proxy-fal - fal.ai proxy (requires FAL_API_KEY)',
                    ],
                    models: {
                        'flux': 'FLUX.1 Schnell (best quality)',
                        'sdxl': 'Stable Diffusion XL',
                        'lightning': 'SDXL Lightning (fastest)',
                    },
                }),
                {
                    headers: {
                        ...CORS_HEADERS,
                        'Content-Type': 'application/json',
                    },
                }
            );
        }

        return errorResponse('Not Found', 404);
    },
};
