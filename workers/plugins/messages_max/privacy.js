(function () {
    'use strict';
    if (window.__fsMaxPrivacyInstalled) return;
    window.__fsMaxPrivacyInstalled = true;
    window.__fsMaxPrivacyCover = false;

    function paint() {
        var root = document.documentElement;
        if (!root) return;
        var cover = document.getElementById('fs-max-privacy');
        if (!window.__fsMaxPrivacyCover) {
            if (cover) cover.remove();
            return;
        }
        if (!cover) {
            cover = document.createElement('div');
            cover.id = 'fs-max-privacy';
            cover.setAttribute('aria-hidden', 'true');
            cover.style.cssText = [
                'position:fixed',
                'inset:0',
                'z-index:2147483647',
                'background:#fff',
                'display:flex',
                'align-items:center',
                'justify-content:center',
                'pointer-events:auto'
            ].join(';');
            if (!document.getElementById('fs-max-privacy-style')) {
                var style = document.createElement('style');
                style.id = 'fs-max-privacy-style';
                style.textContent = '@keyframes fsMaxSpin{to{transform:rotate(360deg)}}';
                root.appendChild(style);
            }
            var mark = document.createElement('div');
            mark.style.cssText = [
                'width:42px',
                'height:42px',
                'border-radius:50%',
                'border:4px solid #d0d0d0',
                'border-top-color:#8a8a8a',
                'box-sizing:border-box',
                'animation:fsMaxSpin 0.9s linear infinite'
            ].join(';');
            cover.appendChild(mark);
            root.appendChild(cover);
        }
        cover.style.display = 'flex';
    }

    window.__fsMaxSetPrivacy = function (on) {
        window.__fsMaxPrivacyCover = !!on;
        paint();
        return window.__fsMaxPrivacyCover;
    };

    document.addEventListener('keydown', function (event) {
        if (!window.__fsMaxPrivacyCover) return;
        event.preventDefault();
        event.stopPropagation();
    }, true);
    document.addEventListener('click', function (event) {
        if (!window.__fsMaxPrivacyCover) return;
        event.preventDefault();
        event.stopPropagation();
    }, true);

    setInterval(paint, 1000);
})();
