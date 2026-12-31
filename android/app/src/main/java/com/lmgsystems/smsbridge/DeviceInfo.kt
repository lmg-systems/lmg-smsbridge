package com.lmgsystems.smsbridge

import android.Manifest
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.os.BatteryManager
import android.os.Build
import android.os.PowerManager
import android.provider.Settings
import android.provider.Telephony
import android.telephony.CellSignalStrengthGsm
import android.telephony.CellSignalStrengthLte
import android.telephony.CellSignalStrengthNr
import android.telephony.CellSignalStrengthWcdma
import android.telephony.SubscriptionManager
import android.telephony.TelephonyManager
import org.json.JSONObject

/** The phone's own state that matters to the gateway: mobile network, battery and what Android must allow. */
object DeviceInfo {

    /** [noCells]: Android reports no mobile cell at all; [signal] null = not known. */
    data class Network(val operator: String, val type: String, val signal: Int?, val airplane: Boolean, val noCells: Boolean) {
        val hasService get() = !airplane && !noCells
        fun toJson(): JSONObject = JSONObject().put("operator", operator).put("type", type).apply { signal?.let { put("signal", it) } }
    }

    data class Battery(val level: Int, val charging: Boolean)

    /** The network of the SIM chosen for SMS. Reading it needs no extra permission. */
    fun network(context: Context): Network {
        val airplane = Settings.Global.getInt(context.contentResolver, Settings.Global.AIRPLANE_MODE_ON, 0) != 0
        var tm = context.getSystemService(TelephonyManager::class.java)
        val sub = SubscriptionManager.getDefaultSmsSubscriptionId()
        if (sub != SubscriptionManager.INVALID_SUBSCRIPTION_ID) tm = tm.createForSubscriptionId(sub)
        val operator = tm.networkOperatorName.orEmpty().trim()
        var type = ""
        var level: Int? = null
        var noCells = false
        if (Build.VERSION.SDK_INT >= 28) {
            val strength = tm.signalStrength
            val cells = strength?.cellSignalStrengths.orEmpty()
            noCells = strength != null && cells.isEmpty()
            val cell = cells.maxByOrNull { it.level }
            if (cell != null) {
                level = strength!!.level
                type = when {
                    cells.any { it is CellSignalStrengthNr } -> "5G"
                    cell is CellSignalStrengthLte -> "LTE"
                    cell is CellSignalStrengthWcdma -> "3G"
                    cell is CellSignalStrengthGsm -> "2G"
                    else -> ""
                }
            }
        }
        return Network(operator, type, if (airplane) null else level, airplane, noCells)
    }

    fun battery(context: Context): Battery? {
        val b = context.registerReceiver(null, IntentFilter(Intent.ACTION_BATTERY_CHANGED)) ?: return null
        val level = b.getIntExtra(BatteryManager.EXTRA_LEVEL, -1) * 100 / maxOf(b.getIntExtra(BatteryManager.EXTRA_SCALE, 100), 1)
        return Battery(level, b.getIntExtra(BatteryManager.EXTRA_PLUGGED, 0) != 0)
    }

    fun canSendSms(context: Context) =
        context.checkSelfPermission(Manifest.permission.SEND_SMS) == PackageManager.PERMISSION_GRANTED

    fun canNotify(context: Context) = Build.VERSION.SDK_INT < 33 ||
        context.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED

    fun notOptimised(context: Context) =
        context.getSystemService(PowerManager::class.java).isIgnoringBatteryOptimizations(context.packageName)

    /** Android refuses to send from an app when the phone has no default SMS app (RESULT_NO_DEFAULT_SMS_APP). */
    fun defaultSmsApp(context: Context): String? {
        val pkg = Telephony.Sms.getDefaultSmsPackage(context) ?: return null
        return try {
            val pm = context.packageManager
            pm.getApplicationLabel(pm.getApplicationInfo(pkg, 0)).toString()
        } catch (e: Exception) {
            pkg
        }
    }
}
