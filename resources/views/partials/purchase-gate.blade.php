{{--
    The Play app sells nothing (#41, Decision 7), so purchase elements are hidden from the first
    paint (#986). activity-heartbeat.js adds akluma-browser to <html> only once it has decided the
    page is in an ordinary browser; anything else (the Play app, an installed web app, a script
    that fails or throws) leaves them hidden. Mark a price, a purchase control or a link that leads
    to one with data-purchase. A link inside a sentence uses data-purchase-href instead of href, so
    its words stay and only become a link in a browser. Inline rather than in app.css, so the rule
    holds even if the stylesheet fails to load.
--}}
<style>
    html:not(.akluma-browser) [data-purchase] { display: none !important; }
    html:not(.akluma-browser) [data-purchase-href] { color: inherit !important; text-decoration: none !important; }
</style>
