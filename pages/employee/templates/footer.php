</div>
    <footer class="main-footer">
        <div class="footer-container">
            <div class="footer-brand-area">
                <img src="<?= BASE_URL ?>assets/images/logo.png" alt="Logo" style="height: 60px;">
                <div>
                    <div style="font-weight: 700; font-size: 1.1rem; color: #243757;">JMT EXPRESS LPG CENTER</div>
                    <div style="font-size: 0.9rem; color: #666;">AUTHORIZED DEALER</div>
                </div>
            </div>
            <div class="footer-contact">
                <ul>
                    <li>
                        <i class="fas fa-map-marker-alt"></i> San Juan Bautista St., Goa, Camarines Sur
                    </li>
                    <li>
                        <i class="fas fa-phone-alt"></i> 0921-463-9975
                    </li>
                    <li>
                        <i class="fab fa-facebook-f"></i> JMT LPG DELIVERY
                    </li>
                </ul>
            </div>
        </div>
    </footer>
    
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const burgerBtn = document.getElementById('burgerBtn');
            const sidebar = document.getElementById('sidebar'); // Uses the ID already in your sidebar.php
            const body = document.body;
            
            // Create the dark overlay dynamically
            const overlay = document.createElement('div');
            overlay.className = 'sidebar-overlay';
            document.body.appendChild(overlay);

            // Function to toggle sidebar classes
            function toggleSidebar() {
                sidebar.classList.toggle('open');
                overlay.classList.toggle('show');
                body.classList.toggle('sidebar-open');
            }

            // Open menu when burger is clicked
            if (burgerBtn) {
                burgerBtn.addEventListener('click', toggleSidebar);
            }

            // Close menu when clicking outside (on the overlay)
            overlay.addEventListener('click', toggleSidebar);
        });
    </script>
</body>
</html>