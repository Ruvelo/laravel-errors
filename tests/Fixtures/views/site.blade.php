<!doctype html>
<html>
<head>
    <title>@yield('title') · Site</title>
    @yield('head')
</head>
<body>
    <header class="site-header">The site's header</header>
    @yield('content')
    <footer class="site-footer">The site's footer</footer>
</body>
</html>
