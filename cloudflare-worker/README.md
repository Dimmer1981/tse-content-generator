# Cloudflare Worker for TSE Content Generator

This Cloudflare Worker provides image generation endpoints for bypassing geo-restrictions and accessing free FLUX models.

## Routes

| Route | Method | Description | Model |
|-------|--------|-------------|-------|
| `/generate` | POST | Cloudflare Workers AI | FLUX 2 Klein 9B/4B |
| `/proxy-puter` | POST | Puter.js proxy | FLUX.1 Schnell |
| `/proxy-fal` | POST | fal.ai proxy | FLUX Pro v1.1 |

## Deployment

### Step 1: Create Worker

1. Go to [Cloudflare Dashboard](https://dash.cloudflare.com/)
2. Navigate to **Workers & Pages** > **Create**
3. Click **Create Worker**
4. Give it a name (e.g., `tse-image-generator`)
5. Click **Deploy** (you'll edit the code next)

### Step 2: Add Worker Code

1. After deployment, click **Edit code**
2. Delete the default code
3. Copy the entire contents of `worker.js` from this repository
4. Paste into the editor
5. Click **Save and deploy**

### Step 3: Enable Workers AI

For the `/generate` route to work, you need Workers AI binding:

1. Go to your Worker settings
2. Click **Settings** > **Bindings**
3. Click **Add binding** > **Workers AI**
4. Name: `AI`
5. Click **Save**

### Step 4: Add FAL_API_KEY (Optional)

For the `/proxy-fal` route:

1. Go to your Worker settings
2. Click **Settings** > **Variables and Secrets**
3. Under **Environment Variables**, click **Add variable**
4. Name: `FAL_API_KEY`
5. Value: Your fal.ai API key
6. Click **Encrypt** to make it a secret
7. Click **Save**

Get your fal.ai key at: https://fal.ai/dashboard/keys

### Step 5: Copy Worker URL

Your Worker URL will be:
```
https://your-worker-name.your-subdomain.workers.dev
```

Copy this URL - you'll need it for WordPress settings.

## WordPress Configuration

1. Go to **TSE Generator** > **Изображения**
2. Find the **Cloudflare Worker** section
3. Paste your Worker URL (e.g., `https://tse-image-generator.example.workers.dev`)
4. Select the model (9B recommended for quality, 4B for speed)
5. Click **Save**

## Testing

### Test via cURL

```bash
# Test Cloudflare Workers AI
curl -X POST https://your-worker.workers.dev/generate \
  -H "Content-Type: application/json" \
  -d '{"prompt":"A cozy kitchen interior"}' \
  -o test-cf.png

# Test Puter.js proxy
curl -X POST https://your-worker.workers.dev/proxy-puter \
  -H "Content-Type: application/json" \
  -d '{"prompt":"A cozy kitchen interior"}'

# Test fal.ai proxy
curl -X POST https://your-worker.workers.dev/proxy-fal \
  -H "Content-Type: application/json" \
  -d '{"prompt":"A cozy kitchen interior","image_size":"landscape_16_9"}'
```

### Test via WordPress

1. Go to **TSE Generator** > **Изображения**
2. Find each provider section
3. Click the **Test** button

## Provider Priority

| Priority | Provider | Notes |
|----------|----------|-------|
| 1 | Mistral FLUX | Requires Mistral API key |
| 2 | Cloudflare AI | Free via Workers AI |
| 3 | Puter.js | Free, no API key needed |
| 4 | fal.ai (proxy) | Requires FAL_API_KEY |
| 5 | Bytez | 250 images/month limit |

## Troubleshooting

### "Workers AI binding not found"

Ensure you added the AI binding in Step 3.

### "FAL_API_KEY not configured"

Add the environment variable in Step 4.

### CORS errors

The Worker includes CORS headers. If you still get errors, check that:
- Your WordPress site can make external requests
- No firewall is blocking the Worker URL

### Rate limits

- Cloudflare Workers AI: Subject to Cloudflare's free tier limits
- Puter.js: Community-powered, may have rate limits
- fal.ai: Based on your account balance

## Cost

- **Cloudflare Workers AI**: Free tier includes ~10,000 neurons/day
- **Puter.js**: Free
- **fal.ai**: ~$0.003 per image

## Security Notes

- The `FAL_API_KEY` is stored as an encrypted secret
- Worker is publicly accessible but only responds to POST requests with valid JSON
- Consider adding authentication if needed for production use
