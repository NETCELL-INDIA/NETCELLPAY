    <footer class="nc-footer">
        <div class="nc-container">
            <div class="nc-footer-grid">
                <div class="nc-footer-brand">
                    <a class="nc-brand nc-brand-footer" href="{{ url('/') }}">
                        @if(!empty($company->company_logo))
                            <img src="{{ rtrim(env('ADMIN_HOST'), '/') }}/company_logo/{{ $company->company_logo }}"
                                alt="{{ $company->company_name }}"
                                onerror="this.hidden=true; this.nextElementSibling.hidden=false;">
                            <span class="nc-brand-fallback" hidden>
                                <span class="nc-brand-symbol"><i class="fas fa-bolt"></i></span>
                                <span>{{ $company->company_name }}</span>
                            </span>
                        @else
                            <span class="nc-brand-symbol"><i class="fas fa-bolt"></i></span>
                            <span>{{ $company->company_name }}</span>
                        @endif
                    </a>
                    <p>Simple, secure digital payment services that help retailers and businesses serve customers better.</p>
                    <div class="nc-footer-trust">
                        <span><i class="fas fa-shield-alt"></i> Secure platform</span>
                        <span><i class="fas fa-headset"></i> Dedicated support</span>
                    </div>
                </div>

                <div class="nc-footer-column">
                    <h3>Company</h3>
                    <a href="{{ url('/') }}">Home</a>
                    <a href="{{ url('/about-us') }}">About us</a>
                    <a href="{{ url('/services') }}">Services</a>
                    <a href="{{ url('/contact') }}">Contact Support</a>
                </div>

                <div class="nc-footer-column">
                    <h3>Legal</h3>
                    <a href="{{ url('/privacy-policy') }}">Privacy policy</a>
                    <a href="{{ url('/delete-account') }}">Delete account</a>
                    <a href="{{ url('/term-and-condition') }}">Terms & conditions</a>
                    <a href="{{ url('/refunds') }}">Refund & cancellation</a>
                    <a href="{{ url('/users/login') }}">Customer login</a>
                </div>

                <div class="nc-footer-column nc-footer-contact">
                    <h3>Contact us</h3>
                    <p><strong>NETCELL RETAIL INDIA PRIVATE LIMITED</strong></p>
                    <a href="mailto:support@netcellpay.in">
                        <i class="fas fa-envelope"></i><span>support@netcellpay.in</span>
                    </a>
                    <a href="{{ url('/contact') }}">
                        <i class="fas fa-headset"></i><span>Contact Support</span>
                    </a>
                    @if(!empty($company->support_number_2) || !empty($company->support_number))
                        <a href="tel:{{ preg_replace('/[^0-9+]/', '', $company->support_number_2 ?: $company->support_number) }}">
                            <i class="fas fa-phone"></i>
                            <span>{{ $company->support_number_2 ?: $company->support_number }}</span>
                        </a>
                    @endif
                    @if(!empty($company->company_address))
                        <p><i class="fas fa-map-marker-alt"></i><span>{{ $company->company_address }}</span></p>
                    @endif
                </div>
            </div>

            @if(!empty($company->google_map_url))
                <div class="nc-footer-map">
                    <iframe src="{{ $company->google_map_url }}" title="{{ $company->company_name }} location"
                        width="100%" height="220" style="border:0;" allowfullscreen loading="lazy"></iframe>
                </div>
            @endif

            <div class="nc-footer-bottom">
                <p>&copy; {{ date('Y') }} {{ $company->company_name ?? 'NETCELL PAY' }}. All rights reserved.</p>
                <p>{{ !empty($company->footer_value) ? $company->footer_value : 'NETCELL PAY — Built for a smarter digital India.' }}</p>
            </div>
        </div>
    </footer>

    @php $sitePopup = function_exists('website_active_popup') ? website_active_popup() : null; @endphp
    @if($sitePopup)
    <div class="nc-site-popup" id="ncSitePopup" data-show-mode="{{ $sitePopup['show_mode'] ?? 'session' }}" data-popup-id="{{ (int) $sitePopup['id'] }}">
        <div class="nc-site-popup-card">
            <button type="button" class="nc-site-popup-close" id="ncSitePopupClose">&times;</button>
            @if(!empty($sitePopup['image_url']))
                @if(!empty($sitePopup['link_url']))
                    <a href="{{ $sitePopup['link_url'] }}"><img src="{{ $sitePopup['image_url'] }}" alt="{{ $sitePopup['title'] }}"></a>
                @else
                    <img src="{{ $sitePopup['image_url'] }}" alt="{{ $sitePopup['title'] }}">
                @endif
            @endif
            @if(($sitePopup['title'] ?? '') !== '' || ($sitePopup['message'] ?? '') !== '' || (!empty($sitePopup['link_url']) && !empty($sitePopup['button_text'])))
                <div class="nc-site-popup-copy">
                    @if(($sitePopup['title'] ?? '') !== '')<strong>{{ $sitePopup['title'] }}</strong>@endif
                    @if(($sitePopup['message'] ?? '') !== '')<p>{{ $sitePopup['message'] }}</p>@endif
                    @if(!empty($sitePopup['link_url']) && !empty($sitePopup['button_text']))
                        <a class="nc-site-popup-btn" href="{{ $sitePopup['link_url'] }}">{{ $sitePopup['button_text'] }}</a>
                    @endif
                </div>
            @endif
        </div>
    </div>
    @endif

    <script src="{{ URL::asset('web_template/js/jquery-1.12.4.min.js') }}"></script>
    <script src="{{ URL::asset('web_template/js/bootstrap.min.js') }}"></script>
    <script src="{{ URL::asset('web_template/js/jquery.appear.js') }}"></script>
    <script src="{{ URL::asset('web_template/js/jquery.easing.min.js') }}"></script>
    <script src="{{ URL::asset('web_template/js/wow.min.js') }}"></script>
    <script>
        (function () {
            var toggle = document.querySelector('.nc-menu-toggle');
            var navigation = document.getElementById('nc-navigation');
            var header = document.getElementById('site-header');

            if (toggle && navigation) {
                toggle.addEventListener('click', function () {
                    var isOpen = navigation.classList.toggle('is-open');
                    toggle.classList.toggle('is-open', isOpen);
                    toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                });
            }

            window.addEventListener('scroll', function () {
                if (header) {
                    header.classList.toggle('is-scrolled', window.scrollY > 12);
                }
            }, { passive: true });

            var popup = document.getElementById('ncSitePopup');
            var closeBtn = document.getElementById('ncSitePopupClose');
            if (popup) {
                var mode = popup.getAttribute('data-show-mode') || 'session';
                var key = 'ncSitePopupClosed' + (popup.getAttribute('data-popup-id') || '');
                var today = new Date().toISOString().slice(0, 10);
                var hidden = mode === 'always' ? false : (mode === 'daily' ? localStorage.getItem(key) === today : sessionStorage.getItem(key) === '1');
                if (!hidden) {
                    popup.classList.add('is-open');
                }
                if (closeBtn) {
                    closeBtn.addEventListener('click', function () {
                        popup.classList.remove('is-open');
                        if (mode === 'daily') localStorage.setItem(key, today);
                        else if (mode !== 'always') sessionStorage.setItem(key, '1');
                    });
                }
            }
        }());
    </script>
</body>
</html>