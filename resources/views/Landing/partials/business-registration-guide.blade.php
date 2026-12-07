<dialog class="registration-guide" id="business-registration-guide" aria-labelledby="registration-guide-title">
    <header class="registration-guide__header">
        <h2 id="registration-guide-title" tabindex="-1" autofocus>Register your business</h2>
        <a href="{{ route('membership-plans') }}" class="registration-guide__skip" aria-label="Skip the guide and continue to plans">
            <span aria-hidden="true">&times;</span>
        </a>
    </header>

    <div class="registration-guide__body">
        <ol class="registration-guide__steps">
            <li>
                <span class="registration-guide__number" aria-hidden="true">1</span>
                <div>
                    <h3>Choose a plan</h3>
                    <p>Compare the available plans and select the one that fits your business.</p>
                </div>
            </li>
            <li>
                <span class="registration-guide__number" aria-hidden="true">2</span>
                <div>
                    <h3>Create and verify your account</h3>
                    <p>Enter your name, email and field of operation. Create a password if signing up with email, then follow the prompt to enter the verification code from your inbox.</p>
                </div>
            </li>
            <li>
                <span class="registration-guide__number" aria-hidden="true">3</span>
                <div>
                    <h3>Set up your workspace</h3>
                    <p>Enter your business name and first branch. Choose a workspace address and select your team size.</p>
                </div>
            </li>
            <li>
                <span class="registration-guide__number" aria-hidden="true">4</span>
                <div>
                    <h3>Open your dashboard</h3>
                    <p>Finish setup to access your workspace and start using the tools included in your one-month free trial.</p>
                </div>
            </li>
        </ol>

        <div class="registration-guide__art" aria-hidden="true">
            <div class="registration-guide__workspace">
                <div class="registration-guide__workspace-top">
                    <img src="{{ asset('assets/img/logos.png') }}" alt="" width="44" height="44">
                    <span></span>
                </div>
                <div class="registration-guide__tiles">
                    <i class="fas fa-user-check"></i>
                    <i class="fas fa-store"></i>
                    <i class="fas fa-chart-column"></i>
                </div>
                <div class="registration-guide__lines"><span></span><span></span></div>
            </div>
            <span class="registration-guide__ready"><i class="fas fa-check"></i></span>
        </div>
    </div>

    <footer class="registration-guide__footer">
        <a href="{{ route('membership-plans') }}" class="registration-guide__continue">
            Continue to plans <i class="fas fa-arrow-right" aria-hidden="true"></i>
        </a>
    </footer>
</dialog>
<script src="{{ asset('js/business-registration-guide.js') }}?v={{ filemtime(public_path('js/business-registration-guide.js')) }}" defer></script>
