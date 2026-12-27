package com.one8finserv.curativecare;

import android.app.Activity;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.pm.ApplicationInfo;
import android.net.Uri;
import android.os.Bundle;
import android.print.PrintAttributes;
import android.print.PrintManager;
import android.util.Base64;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.RenderProcessGoneDetail;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Toast;

import java.io.OutputStream;

/**
 * Curative Care for Android. The screens, sign-in and records are the clinic's own, on the clinic's server;
 * this app gives them a home on the phone and does what a web view cannot: choose a file, save a file,
 * print, and hand links such as WhatsApp to the right app.
 */
public class MainActivity extends Activity {
    private static final int PICK_FILE = 1;
    private static final int SAVE_FILE = 2;

    private WebView web;
    private Uri start;
    private ValueCallback<Uri[]> fileCallback;
    private byte[] toSave;

    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        start = Uri.parse(getString(R.string.start_url));
        boolean debuggable = (getApplicationInfo().flags & ApplicationInfo.FLAG_DEBUGGABLE) != 0;
        WebView.setWebContentsDebuggingEnabled(debuggable);

        web = new WebView(this);
        setContentView(web);
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setDatabaseEnabled(true);
        s.setAllowFileAccess(false);
        s.setUserAgentString(s.getUserAgentString() + " CurativeCareApp/1.0");
        CookieManager.getInstance().setAcceptCookie(true);
        // only the clinic's own pages are ever loaded in this view (see shouldOverrideUrlLoading)
        web.addJavascriptInterface(new Bridge(), "CCNative");
        web.setWebViewClient(new Client());
        web.setWebChromeClient(new Chrome());

        if (state == null || web.restoreState(state) == null) web.loadUrl(start.toString());
    }

    private boolean isOurs(Uri u) {
        return u != null && start.getScheme().equals(u.getScheme()) && start.getAuthority().equals(u.getAuthority())
                && u.getPath() != null && u.getPath().startsWith(start.getPath());
    }

    private void openOutside(Uri u) {
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, u));
        } catch (ActivityNotFoundException e) {
            toast("No app on this phone can open that link");
        }
    }

    private void toast(String text) {
        Toast.makeText(this, text, Toast.LENGTH_LONG).show();
    }

    private class Client extends WebViewClient {
        @Override
        public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
            if (isOurs(request.getUrl())) return false;
            if (request.isForMainFrame()) openOutside(request.getUrl());
            return true;
        }

        @Override
        public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
            if (!request.isForMainFrame()) return;
            String page = "<meta name=viewport content='width=device-width,initial-scale=1'>"
                    + "<body style='font-family:sans-serif;background:#E9EEF2;color:#17293A;padding:40px 24px;text-align:center'>"
                    + "<h2>No connection</h2><p>Curative Care keeps your records on your server, so it needs the internet to open.</p>"
                    + "<p><a href='" + start + "' style='display:inline-block;background:#1F5C8E;color:#fff;padding:14px 28px;border-radius:8px;text-decoration:none'>Try again</a></p></body>";
            view.loadDataWithBaseURL(null, page, "text/html", "utf-8", null);
        }

        @Override
        public boolean onRenderProcessGone(WebView view, RenderProcessGoneDetail detail) {
            recreate();
            return true;
        }
    }

    private class Chrome extends WebChromeClient {
        @Override
        public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
            if (fileCallback != null) fileCallback.onReceiveValue(null);
            fileCallback = callback;
            Intent pick = new Intent(Intent.ACTION_GET_CONTENT).addCategory(Intent.CATEGORY_OPENABLE).setType("*/*");
            StringBuilder wanted = new StringBuilder();
            for (String t : params.getAcceptTypes()) if (t != null && t.contains("/")) wanted.append(t).append(',');
            // backup files are offered under different types by different file managers, so do not filter them
            if (wanted.length() > 0 && wanted.indexOf("application/json") < 0)
                pick.putExtra(Intent.EXTRA_MIME_TYPES, wanted.substring(0, wanted.length() - 1).split(","));
            try {
                startActivityForResult(pick, PICK_FILE);
            } catch (ActivityNotFoundException e) {
                fileCallback = null;
                toast("No file manager found");
                return false;
            }
            return true;
        }
    }

    private class Bridge {
        /** data is a data: URL */
        @JavascriptInterface
        public void save(final String name, String data) {
            int comma = data.indexOf(',');
            if (!data.startsWith("data:") || comma < 0) return;
            String head = data.substring(5, comma);
            final byte[] bytes = head.endsWith(";base64")
                    ? Base64.decode(data.substring(comma + 1), Base64.DEFAULT)
                    : Uri.decode(data.substring(comma + 1)).getBytes(java.nio.charset.StandardCharsets.UTF_8);
            int semi = head.indexOf(';');
            String type = semi < 0 ? head : head.substring(0, semi);
            final String mime = type.isEmpty() ? "application/octet-stream" : type;
            runOnUiThread(new Runnable() {
                @Override
                public void run() {
                    toSave = bytes;
                    Intent i = new Intent(Intent.ACTION_CREATE_DOCUMENT).addCategory(Intent.CATEGORY_OPENABLE)
                            .setType(mime).putExtra(Intent.EXTRA_TITLE, name);
                    try {
                        startActivityForResult(i, SAVE_FILE);
                    } catch (ActivityNotFoundException e) {
                        toast("No file manager found");
                    }
                }
            });
        }

        /** write the sign-in cookie to disk now, so closing the app at once does not lose it */
        @JavascriptInterface
        public void flush() {
            CookieManager.getInstance().flush();
        }

        @JavascriptInterface
        public void print() {
            runOnUiThread(new Runnable() {
                @Override
                public void run() {
                    PrintManager pm = (PrintManager) getSystemService(PRINT_SERVICE);
                    pm.print("Curative Care", web.createPrintDocumentAdapter("Curative Care"), new PrintAttributes.Builder().build());
                }
            });
        }
    }

    @Override
    protected void onActivityResult(int request, int result, Intent data) {
        if (request == PICK_FILE && fileCallback != null) {
            fileCallback.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(result, data));
            fileCallback = null;
        } else if (request == SAVE_FILE) {
            if (result == RESULT_OK && data != null && data.getData() != null && toSave != null) {
                try (OutputStream out = getContentResolver().openOutputStream(data.getData())) {
                    out.write(toSave);
                    toast("Saved");
                } catch (Exception e) {
                    toast("Could not save the file");
                }
            }
            toSave = null;
        }
    }

    @Override
    public void onBackPressed() {
        if (web.canGoBack()) web.goBack();
        else super.onBackPressed();
    }

    @Override
    protected void onSaveInstanceState(Bundle out) {
        super.onSaveInstanceState(out);
        web.saveState(out);
    }

    @Override
    protected void onResume() {
        super.onResume();
        web.onResume();
    }

    @Override
    protected void onPause() {
        web.onPause();
        CookieManager.getInstance().flush();
        super.onPause();
    }
}
