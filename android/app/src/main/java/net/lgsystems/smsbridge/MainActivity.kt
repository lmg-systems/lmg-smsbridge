package net.lgsystems.smsbridge

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Typeface
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.PowerManager
import android.provider.Settings
import android.text.InputType
import android.text.format.DateUtils
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView

class MainActivity : Activity() {

    private lateinit var prefs: Prefs
    private val handler = Handler(Looper.getMainLooper())
    private lateinit var root: LinearLayout
    private var statusView: TextView? = null
    private val refresh = object : Runnable {
        override fun run() {
            updateStatus()
            handler.postDelayed(this, 2000)
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        prefs = Prefs(this)
        root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(dp(20), dp(20), dp(20), dp(20))
        }
        setContentView(ScrollView(this).apply { fitsSystemWindows = true; addView(root) })
    }

    override fun onResume() {
        super.onResume()
        render()
        handler.post(refresh)
    }

    override fun onPause() {
        handler.removeCallbacks(refresh)
        super.onPause()
    }

    private fun render() {
        root.removeAllViews()
        statusView = null
        root.addView(TextView(this).apply {
            text = getString(R.string.app_name)
            textSize = 24f
            typeface = Typeface.DEFAULT_BOLD
        })
        if (prefs.paired) renderPaired() else renderPairing()
    }

    private fun renderPairing() {
        root.addView(text(getString(R.string.pair_intro)))
        val server = field(getString(R.string.server_hint), prefs.server.ifEmpty { "https://" }, InputType.TYPE_TEXT_VARIATION_URI)
        val code = field(getString(R.string.code_hint), "", InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS)
        val name = field(getString(R.string.name_hint), prefs.deviceName.ifEmpty { Build.MANUFACTURER + " " + Build.MODEL }, 0)
        val error = text("").apply { setTextColor(0xFFB42318.toInt()) }
        val button = button(getString(R.string.pair)) {}
        button.setOnClickListener {
            val url = server.text.toString().trim().trimEnd('/')
            if (!url.startsWith("http://") && !url.startsWith("https://")) {
                error.text = getString(R.string.error_url)
                return@setOnClickListener
            }
            button.isEnabled = false
            error.text = getString(R.string.pairing)
            Thread {
                try {
                    val api = Api(url)
                    val answer = api.pair(code.text.toString().trim(), name.text.toString().trim(), prefs.deviceKey)
                    runOnUiThread {
                        prefs.server = api.server
                        prefs.deviceName = answer.optString("name", name.text.toString().trim())
                        prefs.alias = answer.optString("alias")
                        prefs.token = answer.getString("token")
                        render()
                    }
                } catch (e: Exception) {
                    runOnUiThread {
                        error.text = getString(R.string.pair_failed, e.message ?: e.javaClass.simpleName)
                        button.isEnabled = true
                    }
                }
            }.start()
        }
        root.addView(error)
    }

    private fun renderPaired() {
        root.addView(text(getString(R.string.paired_to, prefs.server)))
        val name = field(getString(R.string.name_hint), prefs.deviceName, 0)
        val nameStatus = text("").apply { alpha = 0.7f }
        if (prefs.alias.isNotEmpty()) nameStatus.text = getString(R.string.alias_on_server, prefs.alias)
        val save = button(getString(R.string.save_name)) {}
        save.setOnClickListener {
            val newName = name.text.toString().trim()
            if (newName.isEmpty()) return@setOnClickListener
            save.isEnabled = false
            nameStatus.text = getString(R.string.saving)
            Thread {
                try {
                    val answer = Api(prefs.server, prefs.token).hello(newName, prefs.deviceKey)
                    runOnUiThread {
                        prefs.deviceName = answer.optString("name", newName)
                        prefs.alias = answer.optString("alias")
                        nameStatus.text = getString(R.string.name_saved) +
                            if (prefs.alias.isNotEmpty()) " " + getString(R.string.alias_on_server, prefs.alias) else ""
                        save.isEnabled = true
                    }
                } catch (e: Exception) {
                    runOnUiThread {
                        nameStatus.text = getString(R.string.name_failed, e.message ?: e.javaClass.simpleName)
                        save.isEnabled = true
                    }
                }
            }.start()
        }
        root.addView(nameStatus)
        if (prefs.server.startsWith("http://")) {
            root.addView(text(getString(R.string.warn_http)).apply { setTextColor(0xFFB54708.toInt()) })
        }
        statusView = text("").apply { textSize = 16f; setPadding(0, dp(16), 0, dp(16)) }
        root.addView(statusView)

        val running = GatewayService.isRunning()
        button(getString(if (running) R.string.stop else R.string.start)) {
            if (GatewayService.isRunning()) {
                prefs.enabled = false
                GatewayService.stop(this)
                handler.postDelayed({ render() }, 300)
            } else if (askPermissions()) {
                prefs.enabled = true
                GatewayService.start(this)
                handler.postDelayed({ render() }, 300)
            }
        }
        val pm = getSystemService(PowerManager::class.java)
        if (!pm.isIgnoringBatteryOptimizations(packageName)) {
            root.addView(text(getString(R.string.battery_intro)))
            button(getString(R.string.battery)) {
                startActivity(Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, Uri.parse("package:$packageName")))
            }
        }
        root.addView(text(getString(R.string.tips)).apply { setPadding(0, dp(16), 0, 0); alpha = 0.7f })
        root.addView(text(getString(R.string.device_key, prefs.deviceKey)).apply { alpha = 0.5f; textSize = 12f })
        button(getString(R.string.unpair)) {
            AlertDialog.Builder(this).setTitle(R.string.app_name)
                .setMessage(R.string.unpair_confirm)
                .setPositiveButton(R.string.unpair) { _, _ ->
                    GatewayService.stop(this)
                    prefs.forget()
                    render()
                }
                .setNegativeButton(android.R.string.cancel, null)
                .show()
        }
    }

    private fun updateStatus() {
        val v = statusView ?: return
        if (!prefs.paired) { render(); return }
        val day = GatewayService.today()
        val contact = if (prefs.lastContact == 0L) "—"
            else DateUtils.getRelativeTimeSpanString(prefs.lastContact, System.currentTimeMillis(), DateUtils.SECOND_IN_MILLIS)
        val lines = mutableListOf(
            getString(R.string.status_state, if (GatewayService.isRunning()) prefs.state else getString(R.string.state_stopped)),
            getString(R.string.status_contact, contact),
            getString(R.string.status_today, prefs.count("sent", day), prefs.count("failed", day)),
            getString(R.string.status_pending, prefs.reports().size),
        )
        if (prefs.lastError.isNotEmpty()) lines.add(getString(R.string.status_error, prefs.lastError))
        v.text = lines.joinToString("\n")
    }

    /** Returns true when SEND_SMS (and notifications) are granted; asks otherwise. */
    private fun askPermissions(): Boolean {
        val wanted = mutableListOf(Manifest.permission.SEND_SMS)
        if (Build.VERSION.SDK_INT >= 33) wanted.add(Manifest.permission.POST_NOTIFICATIONS)
        val missing = wanted.filter { checkSelfPermission(it) != PackageManager.PERMISSION_GRANTED }
        if (missing.isEmpty()) return true
        requestPermissions(missing.toTypedArray(), 1)
        return false
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (checkSelfPermission(Manifest.permission.SEND_SMS) == PackageManager.PERMISSION_GRANTED) {
            prefs.enabled = true
            GatewayService.start(this)
            handler.postDelayed({ render() }, 300)
        } else {
            AlertDialog.Builder(this).setTitle(R.string.app_name).setMessage(R.string.sms_denied).setPositiveButton(android.R.string.ok, null).show()
        }
    }

    private fun dp(v: Int) = (v * resources.displayMetrics.density).toInt()

    private fun text(s: String) = TextView(this).apply { text = s; setPadding(0, dp(8), 0, dp(8)) }

    private fun field(hint: String, value: String, type: Int): EditText = EditText(this).apply {
        this.hint = hint
        setText(value)
        inputType = InputType.TYPE_CLASS_TEXT or type
        isSingleLine = true
        root.addView(TextView(this@MainActivity).apply { text = hint; setPadding(0, dp(12), 0, 0) })
        root.addView(this)
    }

    private fun button(label: String, onClick: () -> Unit): Button = Button(this).apply {
        text = label
        setOnClickListener { onClick() }
        layoutParams = LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT)
            .apply { topMargin = dp(8) }
        root.addView(this)
    }
}
