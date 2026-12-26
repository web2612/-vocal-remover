// Cloudflare Worker entry for VocalRemover.group static site + /api/* fallback
export default {
  async fetch(request, env) {
    const url = new URL(request.url);

    if (url.pathname.startsWith('/api/')) {
      const gatewayUrl = env.PROVIDER_GATEWAY_URL;
      if (gatewayUrl) {
        const targetUrl = gatewayUrl.replace(/\/$/, '') + url.pathname + url.search;
        const proxyHeaders = new Headers(request.headers);
        proxyHeaders.delete('cf-connecting-ip');
        proxyHeaders.delete('cf-ray');
        proxyHeaders.delete('cf-visitor');

        try {
          const response = await fetch(targetUrl, {
            method: request.method,
            headers: proxyHeaders,
            body: ['GET', 'HEAD'].includes(request.method) ? undefined : request.body,
            redirect: 'follow',
          });
          const responseHeaders = new Headers(response.headers);
          if (!responseHeaders.has('Access-Control-Allow-Origin')) {
            responseHeaders.set('Access-Control-Allow-Origin', url.origin);
            responseHeaders.set('Access-Control-Allow-Credentials', 'true');
          }
          return new Response(response.body, {
            status: response.status,
            statusText: response.statusText,
            headers: responseHeaders,
          });
        } catch (err) {
          return Response.json(
            {
              code: 'unavailable',
              message: 'Audio processing gateway is temporarily unreachable. Switching to browser processing.',
              details: err?.message,
            },
            { status: 503, headers: { 'Cache-Control': 'private, no-store' } }
          );
        }
      }

      return Response.json(
        {
          code: 'unavailable',
          message: 'Audio processing server is not configured. Switching to browser processing.',
        },
        { status: 503, headers: { 'Cache-Control': 'private, no-store' } }
      );
    }

    return env.ASSETS.fetch(request);
  },
};
