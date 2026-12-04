/*
 * 1. Scripts such as WooCommerce variations swap img.src, but browsers prefer <source>: switch sources off while another image is shown.
 * 2. A cached page may point at a WebP or AVIF copy that is gone, and browsers do not fall back on their own: show the original file.
 */
(function () {
    "use strict";

    var name = function (url) {
        return (url || "").split(/[?#]/)[0].split("/").pop();
    };

    var ours = function (image) {
        return image && image.nodeName === "IMG" && image.hasAttribute("data-helios") && image.parentNode && image.parentNode.nodeName === "PICTURE";
    };

    var each = function (image, callback) {
        Array.prototype.slice.call(image.parentNode.children).forEach(function (node) {
            if (node.nodeName === "SOURCE") {
                callback(node);
            }
        });
    };

    var sync = function (image) {
        if (!ours(image)) {
            return;
        }

        var same = name(image.getAttribute("src")) === image.getAttribute("data-helios");

        each(image, function (source) {
            if (same) {
                source.removeAttribute("media");
            } else {
                source.setAttribute("media", "not all");
            }
        });
    };

    var recover = function (image) {
        // Only when a Helios copy failed. Removing the sources makes the browser load the <img> file.
        if (ours(image) && name(image.currentSrc).indexOf(".helios.") !== -1) {
            each(image, function (source) {
                image.parentNode.removeChild(source);
            });
        }
    };

    document.addEventListener("error", function (event) {
        recover(event.target);
    }, true);

    // Errors that happened before this script ran.
    Array.prototype.forEach.call(document.querySelectorAll("img[data-helios]"), function (image) {
        if (image.complete && image.naturalWidth === 0) {
            recover(image);
        }
    });

    new MutationObserver(function (records) {
        records.forEach(function (record) {
            sync(record.target);
        });
    }).observe(document.documentElement, { attributes: true, attributeFilter: ["src", "srcset"], subtree: true });
})();
