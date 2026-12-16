/**
 * Shared Firebase Public Client Configuration & Auth Token Helper for Taqi Garden Admin
 */
(function (global) {
    'use strict';

    global.TaqiFirebaseConfig = {
        apiKey: "AIzaSyA51F2pPZUWmdOaYqsihD78LTrvnXDqXn4",
        authDomain: "taqi-4a756.firebaseapp.com",
        projectId: "taqi-4a756",
        storageBucket: "taqi-4a756.firebasestorage.app",
        messagingSenderId: "836265831490",
        appId: "1:836265831490:web:38277600db742f145451db"
    };

    global.TaqiEscapeHtml = function (str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    };

    global.TaqiAuth = {
        _authInstance: null,
        setAuthInstance: function (authInstance) {
            this._authInstance = authInstance;
        },
        getIdToken: async function () {
            if (!this._authInstance || !this._authInstance.currentUser) {
                return '';
            }
            return await this._authInstance.currentUser.getIdToken();
        },
        getAuthHeaders: async function () {
            var token = await this.getIdToken();
            if (!token) return {};
            return {
                'Authorization': 'Bearer ' + token,
                'X-Firebase-Token': token
            };
        }
    };
})(window);
