export function publicPath(pathname: string): string {
  const withoutIndex = pathname.replace(/\/index\.html$/, '/');
  const withoutHtml = withoutIndex.replace(/\.html$/, '');

  if (!withoutHtml || withoutHtml === '/') {
    return '/';
  }

  return withoutHtml.endsWith('/') ? withoutHtml.slice(0, -1) : withoutHtml;
}
