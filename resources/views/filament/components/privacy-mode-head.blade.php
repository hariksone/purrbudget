<script>
    (function () {
        var STORAGE_KEY = 'purrbudget:privacy-mode';
        var CLASS_NAME = 'mur-privacy-mode';

        function readStored() {
            try {
                return window.localStorage.getItem(STORAGE_KEY) === '1';
            } catch (e) {
                return false;
            }
        }

        function applyPrivacy(enabled) {
            document.documentElement.classList.toggle(CLASS_NAME, Boolean(enabled));
        }

        applyPrivacy(readStored());

        window.purrPrivacy = {
            isEnabled: function () {
                return document.documentElement.classList.contains(CLASS_NAME);
            },
            set: function (enabled) {
                var next = Boolean(enabled);
                applyPrivacy(next);

                try {
                    window.localStorage.setItem(STORAGE_KEY, next ? '1' : '0');
                } catch (e) {}

                window.dispatchEvent(new CustomEvent('purr-privacy-changed', {
                    detail: { enabled: next },
                }));
            },
            toggle: function () {
                this.set(! this.isEnabled());
            },
        };

        window.addEventListener('storage', function (event) {
            if (event.key === STORAGE_KEY) {
                var enabled = event.newValue === '1';
                applyPrivacy(enabled);
                window.dispatchEvent(new CustomEvent('purr-privacy-changed', {
                    detail: { enabled: enabled },
                }));
            }
        });

        document.addEventListener('livewire:navigated', function () {
            applyPrivacy(readStored());
        });

        document.addEventListener('keydown', function (event) {
            if (! event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
                return;
            }

            if ((event.code !== 'KeyH' && (event.key || '').toLowerCase() !== 'h')) {
                return;
            }

            var target = event.target;

            if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.tagName === 'SELECT' || target.isContentEditable)) {
                return;
            }

            event.preventDefault();
            window.purrPrivacy.toggle();
        });
    })();
</script>
