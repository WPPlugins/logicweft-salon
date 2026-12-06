/**
 * The address of a route under a REST root. With pretty permalinks the root is `https://site/wp-json/…/` and the
 * path resolves against it. With plain permalinks WordPress hands out `https://site/index.php?rest_route=/…/`:
 * resolving a path against that drops the query and asks the home page, so the path joins `rest_route` instead.
 */
export function endpoint(root: string, path: string): URL {
  const relative = path.replace(/^\/+/, '');
  const url = new URL(root);
  const route = url.searchParams.get('rest_route');
  if (route === null) return new URL(relative, root);
  url.searchParams.set('rest_route', `${route.replace(/\/+$/, '')}/${relative}`);
  return url;
}
