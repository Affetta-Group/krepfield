#!/usr/bin/env python3
"""Read-only public, authenticated API, and local HAR diagnostics for Krepfield."""

import argparse
import base64
import getpass
import json
import re
from concurrent.futures import ThreadPoolExecutor
from datetime import date
from decimal import Decimal
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import parse_qsl, urlencode, urljoin, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener

SITE = 'https://krepfield.ru'
PAYKEEPER = 'https://krepfield.server.paykeeper.ru'
PUBLIC_URLS = (
    SITE + '/', SITE + '/catalog/', SITE + '/personal/cart/',
    SITE + '/personal/order/', SITE + '/personal/order/payment/',
    PAYKEEPER + '/', PAYKEEPER + '/create',
)
ERRORS = (
    'Сетевая ошибка при отправке запроса',
    'Платежный шлюз вернул ошибку',
    'Платёжный шлюз вернул ошибку',
    'Неправильная сумма',
)
API_PATHS = ('/info/organization/enabledbuttons/', '/info/systems/list/')


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def route(url):
    """Keep the host and route without payment tokens or data in path/query."""
    parts = urlsplit(url)
    allowed_paths = {urlsplit(item).path for item in PUBLIC_URLS}
    allowed_paths.update(('/auth/', '/login', '/login/', '/create/', '/personal/'))
    if parts.path.startswith('/bill/'):
        path = '/bill/[id]'
    elif parts.path in allowed_paths:
        path = parts.path
    else:
        path = '/[other]'
    return (parts.hostname or '') + path


def message(body):
    return next((error for error in ERRORS if error in body), None)


def public_probe(url):
    opener = build_opener(NoRedirect())
    chain = []
    for _ in range(5):
        try:
            response = opener.open(Request(url, headers={'User-Agent': 'Mozilla/5.0'}), timeout=12)
        except HTTPError as error:
            response = error
        except (URLError, TimeoutError) as error:
            chain.append({'route': route(url), 'network_error': str(error)})
            break
        with response:
            row = {'route': route(url), 'http': response.code}
            chain.append(row)
            target = response.headers.get('Location')
            if response.code in (301, 302, 303, 307, 308) and target:
                url = urljoin(url, target)
                if urlsplit(url).hostname not in (urlsplit(SITE).hostname, urlsplit(PAYKEEPER).hostname) or urlsplit(url).scheme != 'https':
                    row['redirect'] = route(url)
                    break
                continue
            row['message'] = message(response.read(512_000).decode('utf-8', 'replace'))
            break
    return chain


def api_probe(start, end):
    user = input('PayKeeper API login: ')
    auth = base64.b64encode(f'{user}:{getpass.getpass("PayKeeper API password: ")}'.encode()).decode()
    opener = build_opener(NoRedirect())
    query = urlencode({'start': start.isoformat(), 'end': end.isoformat()})
    paths = (*API_PATHS, '/info/systems/sums/?' + query, '/info/errors/bydate/?' + query)
    result = {}
    for path in paths:
        request = Request(PAYKEEPER + path, headers={'Authorization': 'Basic ' + auth, 'Accept': 'application/json'})
        try:
            with opener.open(request, timeout=15) as response:
                data = json.load(response)
        except HTTPError as error:
            error.close()
            result[path] = {'http': error.code}
            continue
        except (URLError, TimeoutError, ValueError):
            result[path] = {'error': 'Network error or response is not JSON'}
            continue
        if path.startswith('/info/errors/'):
            rows = data.get('totalWithGroup') if isinstance(data, dict) else None
            fields = ('error_code', 'total', 'user_description')
        elif path == API_PATHS[0]:
            result[path] = data if isinstance(data, list) and all(isinstance(item, str) for item in data) else {'error': 'Unexpected response'}
            continue
        else:
            rows = data
            fields = ('id', 'system_description', 'site_description', 'success', 'account', 'stuck', 'currency')
        result[path] = [{key: row.get(key) for key in fields if key in row} for row in rows if isinstance(row, dict)] if isinstance(rows, list) else {'error': 'Unexpected response'}
    return result


def numeric(value):
    return str(value) if re.fullmatch(r'\d{1,15}(?:\.\d{1,2})?', str(value)) else None


def cart_summary(raw, total):
    try:
        rows = json.loads(raw)
        if not isinstance(rows, list):
            return {'valid': False}
        amounts = [numeric(row['sum']) for row in rows]
        if any(amount is None for amount in amounts):
            return {'valid': False}
        subtotal = sum(map(Decimal, amounts), Decimal('0'))
        return {'items': len(rows), 'total': str(subtotal), 'matches_sum': total is not None and subtotal == Decimal(total)}
    except (ValueError, KeyError, TypeError):
        return {'valid': False}


def header(headers, name):
    return next((item['value'] for item in headers if item['name'].lower() == name), '')


def har_probe(path):
    report = []
    with path.open(encoding='utf-8-sig') as source:
        entries = json.load(source)['log']['entries']
    for entry in entries:
        request = entry['request']
        response = entry['response']
        url = urlsplit(request['url'])
        if url.hostname != urlsplit(PAYKEEPER).hostname:
            continue
        if url.path.rstrip('/') != '/create' and not url.path.startswith('/bill/'):
            continue

        post = request.get('postData', {})
        if post.get('params'):
            fields = {param['name']: param.get('value', '') for param in post['params']}
        elif post.get('mimeType', '').startswith('application/x-www-form-urlencoded'):
            fields = dict(parse_qsl(post.get('text', ''), keep_blank_values=True))
        else:
            fields = {}

        content = response.get('content', {})
        body = content.get('text', '')
        if content.get('encoding') == 'base64':
            body = base64.b64decode(body).decode('utf-8', 'replace')
        referer = header(request.get('headers', []), 'referer')
        origin = header(request.get('headers', []), 'origin')
        location = response.get('redirectURL') or header(response.get('headers', []), 'location')
        total = numeric(fields.get('sum'))
        payment_type = fields.get('pstype', '')
        report.append({
            'started': entry.get('startedDateTime'),
            'method': request['method'],
            'route': route(request['url']),
            'origin_host': urlsplit(origin).hostname,
            'referer': route(referer) if referer else None,
            'http': response['status'],
            'redirect': route(urljoin(request['url'], location)) if location else None,
            'message': message(body),
            'response_body_present': bool(body),
            'create_confirmed': fields.get('create_confirmed') == 'yes',
            'pstype': payment_type if re.fullmatch(r'[A-Za-z0-9._-]{1,60}', payment_type) else None,
            'sum': total,
            'cart': cart_summary(fields['cart'], total) if fields.get('cart') else None,
        })
    return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest='mode', required=True)
    modes.add_parser('public', help='GET public site and gateway routes')
    har = modes.add_parser('har', help='Summarize local HAR files without making network requests')
    har.add_argument('paths', nargs='+', type=Path)
    api = modes.add_parser('api', help='GET enabled buttons, historical systems and aggregate error counts')
    api.add_argument('start', type=date.fromisoformat)
    api.add_argument('end', type=date.fromisoformat)
    args = parser.parse_args()
    if args.mode == 'public':
        with ThreadPoolExecutor(max_workers=4) as pool:
            result = list(pool.map(public_probe, PUBLIC_URLS))
    elif args.mode == 'har':
        result = {path.name: har_probe(path) for path in args.paths}
    else:
        if args.end < args.start:
            parser.error('end must be on or after start')
        result = api_probe(args.start, args.end)
    print(json.dumps(result, indent=2, ensure_ascii=False))


if __name__ == '__main__':
    main()
