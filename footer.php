<footer style="background: #222; color: white; text-align: center; padding: 10px 0; width: 100%; position: relative; bottom: 0; left: 0; margin-top: auto;">
    <p class="mb-0">Copyright &copy; 2025, Designed by <strong>Hakar</strong> & Re-developed by <strong>Hastyar</strong></p>
</footer>

<script>
    // Ensure the footer stays at the bottom of the viewport when content is short
    document.addEventListener("DOMContentLoaded", function () {
        let body = document.body;
        let html = document.documentElement;
        let footer = document.querySelector("footer");

        let contentHeight = body.scrollHeight; // Total height of the page content
        let viewportHeight = window.innerHeight; // Viewport height
        let footerHeight = footer.offsetHeight; // Footer height

        if (contentHeight < viewportHeight) {
            footer.style.position = "fixed";
            footer.style.bottom = "0";
        } else {
            footer.style.position = "relative";
        }
    });
</script>


<!-- ✅ Ensure Bootstrap JavaScript is included -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
