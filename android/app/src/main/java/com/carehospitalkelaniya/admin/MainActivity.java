package com.carehospitalkelaniya.admin;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.Context;
import android.content.Intent;
import android.content.res.ColorStateList;
import android.graphics.Bitmap;
import android.graphics.Insets;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowInsets;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;
import android.window.OnBackInvokedDispatcher;

/**
 * The Care Hospital admin panel in an app: one WebView on the hospital's own site.
 * Pages of the hospital's site stay in the app; every other link (phone, WhatsApp, maps, YouTube) opens in the
 * phone's own apps. File uploads, downloads (CSV, PDFs) and printing (A5 invoices and slips, A4 lab reports) work as in a browser.
 */
public class MainActivity extends Activity {

    private static final int FILE_CHOOSER = 1;

    private WebView web;
    private ProgressBar progress;
    private View offline;
    private ValueCallback<Uri[]> pendingFiles;
    private long lastPrintAt;

    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        buildViews();
        setUpWebView();
        setUpBack();

        if (state != null) web.restoreState(state);
        if (web.getUrl() == null) web.loadUrl(BuildConfig.ADMIN_URL);
    }

    // ---------------------------------------------------------------- views

    private void buildViews() {
        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(getColor(R.color.white));

        web = new WebView(this);
        root.addView(web, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));

        progress = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        progress.setMax(100);
        progress.setProgressTintList(ColorStateList.valueOf(getColor(R.color.red)));
        progress.setProgressBackgroundTintList(ColorStateList.valueOf(getColor(R.color.white)));
        FrameLayout.LayoutParams bar = new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(4), Gravity.TOP);
        root.addView(progress, bar);

        offline = buildOfflineView();
        offline.setVisibility(View.GONE);
        root.addView(offline, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));

        // Android 15+ draws apps edge to edge: keep the page clear of the status bar, navigation bar and keyboard
        root.setOnApplyWindowInsetsListener((v, insets) -> {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                Insets i = insets.getInsets(WindowInsets.Type.systemBars() | WindowInsets.Type.ime() | WindowInsets.Type.displayCutout());
                v.setPadding(i.left, i.top, i.right, i.bottom);
            } else {
                v.setPadding(insets.getSystemWindowInsetLeft(), insets.getSystemWindowInsetTop(),
                        insets.getSystemWindowInsetRight(), insets.getSystemWindowInsetBottom());
            }
            return insets;
        });
        getWindow().getDecorView().setBackgroundColor(getColor(R.color.navy));
        setContentView(root);
    }

    private View buildOfflineView() {
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setGravity(Gravity.CENTER);
        box.setPadding(dp(32), dp(32), dp(32), dp(32));
        box.setBackgroundColor(getColor(R.color.page));

        TextView title = new TextView(this);
        title.setText(R.string.offline_title);
        title.setTextSize(20);
        title.setTextColor(getColor(R.color.navy));
        title.setTypeface(title.getTypeface(), android.graphics.Typeface.BOLD);
        title.setGravity(Gravity.CENTER);
        box.addView(title);

        TextView text = new TextView(this);
        text.setText(R.string.offline_text);
        text.setTextSize(15);
        text.setGravity(Gravity.CENTER);
        text.setPadding(0, dp(12), 0, dp(20));
        box.addView(text);

        Button retry = new Button(this);
        retry.setText(R.string.try_again);
        retry.setTextColor(getColor(R.color.white));
        retry.setBackgroundTintList(ColorStateList.valueOf(getColor(R.color.navy)));
        retry.setOnClickListener(v -> {
            offline.setVisibility(View.GONE);
            if (web.getUrl() == null) web.loadUrl(BuildConfig.ADMIN_URL);
            else web.reload();
        });
        box.addView(retry);
        return box;
    }

    // ---------------------------------------------------------------- web view

    @SuppressLint({"SetJavaScriptEnabled", "JavascriptInterface"})
    private void setUpWebView() {
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);                // the admin panel needs it; only the hospital's own site loads here
        s.setDomStorageEnabled(true);
        s.setSupportMultipleWindows(false);          // target="_blank" opens in the same view
        s.setAllowFileAccess(false);
        s.setAllowContentAccess(false);
        s.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);
        s.setBuiltInZoomControls(true);
        s.setDisplayZoomControls(false);
        s.setUserAgentString(s.getUserAgentString() + " CareHospitalAdminApp/" + BuildConfig.VERSION_NAME);

        CookieManager cookies = CookieManager.getInstance();
        cookies.setAcceptCookie(true);
        cookies.setAcceptThirdPartyCookies(web, false);

        web.addJavascriptInterface(new AppBridge(), "CareHospitalApp");

        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri uri = request.getUrl();
                if (isOwnSite(uri)) return false;
                openOutside(uri);
                return true;
            }

            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                offline.setVisibility(View.GONE);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                CookieManager.getInstance().flush();
                // window.print() does nothing in a WebView: send it to Android's print service instead.
                // "?print=1" pages call print on load, which may already have happened, so print those once here.
                String js = "window.print=function(){CareHospitalApp.print(document.title)};";
                if (url != null && url.contains("print=1")) js += "window.print();";
                view.evaluateJavascript(js, null);
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame()) offline.setVisibility(View.VISIBLE);
            }
        });

        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onProgressChanged(WebView view, int p) {
                progress.setProgress(p);
                progress.setVisibility(p < 100 ? View.VISIBLE : View.GONE);
            }

            @Override
            public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
                if (pendingFiles != null) pendingFiles.onReceiveValue(null);
                pendingFiles = callback;
                try {
                    startActivityForResult(Intent.createChooser(params.createIntent(), getString(R.string.choose_file)), FILE_CHOOSER);
                    return true;
                } catch (ActivityNotFoundException e) {
                    pendingFiles = null;
                    Toast.makeText(MainActivity.this, R.string.no_app, Toast.LENGTH_LONG).show();
                    return false;
                }
            }
        });

        web.setDownloadListener((url, userAgent, contentDisposition, mimeType, length) -> download(url, userAgent, contentDisposition, mimeType));
    }

    private boolean isOwnSite(Uri uri) {
        String host = uri.getHost();
        return "https".equals(uri.getScheme()) && host != null
                && (host.equals(BuildConfig.SITE_HOST) || host.equals("www." + BuildConfig.SITE_HOST));
    }

    private void openOutside(Uri uri) {
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, uri).addCategory(Intent.CATEGORY_BROWSABLE));
        } catch (ActivityNotFoundException e) {
            Toast.makeText(this, R.string.no_app, Toast.LENGTH_LONG).show();
        }
    }

    // ---------------------------------------------------------------- downloads (CSV exports, PDFs)

    private void download(String url, String userAgent, String contentDisposition, String mimeType) {
        Uri uri = Uri.parse(url);
        if (!isOwnSite(uri)) { openOutside(uri); return; }
        try {
            String name = URLUtil.guessFileName(url, contentDisposition, mimeType);
            DownloadManager.Request r = new DownloadManager.Request(uri)
                    .setMimeType(mimeType)
                    .addRequestHeader("Cookie", CookieManager.getInstance().getCookie(url))   // the signed-in session
                    .addRequestHeader("User-Agent", userAgent)
                    .setTitle(name)
                    .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                r.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name);
            } else {
                r.setDestinationInExternalFilesDir(this, Environment.DIRECTORY_DOWNLOADS, name);   // no storage permission needed
            }
            ((DownloadManager) getSystemService(Context.DOWNLOAD_SERVICE)).enqueue(r);
            Toast.makeText(this, getString(R.string.downloading, name), Toast.LENGTH_SHORT).show();
        } catch (RuntimeException e) {
            Toast.makeText(this, R.string.download_failed, Toast.LENGTH_LONG).show();
        }
    }

    // ---------------------------------------------------------------- printing

    private class AppBridge {
        @JavascriptInterface
        public void print(String title) {
            runOnUiThread(() -> printPage(title));
        }
    }

    private void printPage(String title) {
        long now = System.currentTimeMillis();
        if (now - lastPrintAt < 2000) return;    // a "?print=1" page can ask twice
        lastPrintAt = now;
        String job = (title == null || title.isEmpty()) ? getString(R.string.app_name) : title;
        PrintDocumentAdapter adapter = web.createPrintDocumentAdapter(job);
        PrintAttributes.Builder attrs = new PrintAttributes.Builder();
        String url = web.getUrl();
        if (url != null && (url.contains("/invoice.php") || url.contains("/slip.php"))) {
            attrs.setMediaSize(PrintAttributes.MediaSize.ISO_A5);   // invoices and doctor slips are A5
        } else if (url != null && url.contains("/lab_result.php")) {
            attrs.setMediaSize(PrintAttributes.MediaSize.ISO_A4);   // lab reports are A4
        }
        ((PrintManager) getSystemService(Context.PRINT_SERVICE)).print(job, adapter, attrs.build());
    }

    // ---------------------------------------------------------------- back button, files, lifecycle

    private void setUpBack() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            getOnBackInvokedDispatcher().registerOnBackInvokedCallback(OnBackInvokedDispatcher.PRIORITY_DEFAULT, this::goBack);
        }
    }

    private void goBack() {
        if (offline.getVisibility() == View.VISIBLE && web.canGoBack()) offline.setVisibility(View.GONE);
        if (web.canGoBack()) web.goBack();
        else finish();
    }

    @Override
    @SuppressWarnings("deprecation")
    @SuppressLint("GestureBackNavigation")   // only reached on Android 12 and older: newer versions use the callback above
    public void onBackPressed() {
        goBack();
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        if (requestCode == FILE_CHOOSER && pendingFiles != null) {
            pendingFiles.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(resultCode, data));
            pendingFiles = null;
            return;
        }
        super.onActivityResult(requestCode, resultCode, data);
    }

    @Override
    protected void onSaveInstanceState(Bundle out) {
        super.onSaveInstanceState(out);
        web.saveState(out);
    }

    @Override
    protected void onPause() {
        super.onPause();
        CookieManager.getInstance().flush();   // stay signed in after the app is closed
    }

    @Override
    protected void onDestroy() {
        web.destroy();
        super.onDestroy();
    }

    private int dp(int v) {
        return Math.round(v * getResources().getDisplayMetrics().density);
    }
}
