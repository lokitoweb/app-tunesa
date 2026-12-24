package com.tunesa.mobile

import android.app.Activity
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.provider.Settings
import androidx.core.content.FileProvider
import com.google.android.play.core.appupdate.AppUpdateManagerFactory
import com.google.android.play.core.appupdate.AppUpdateOptions
import com.google.android.play.core.install.model.AppUpdateType
import com.google.android.play.core.install.model.UpdateAvailability
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel
import java.io.File
import java.security.MessageDigest
import kotlin.concurrent.thread

/** Clase propia: así no choca con el FileProvider que declara otro plugin. */
class UpdateFileProvider : FileProvider()

/**
 * Actualización dentro de la app. La descarga la hace Dart (AppUpdater) en cache/updates/<versionCode>.apk;
 * aquí se comprueba la huella y se abre el instalador de Android, que además exige la misma firma.
 * Si la app viene de Google Play, la actualiza la propia tienda.
 */
class AppUpdate(private val activity: Activity) {
    fun register(messenger: BinaryMessenger) {
        cleanUp()
        MethodChannel(messenger, "tunesa/app_update").setMethodCallHandler { call, result ->
            when (call.method) {
                "abi" -> result.success(Build.SUPPORTED_ABIS.firstOrNull())
                "canInstall" -> result.success(canInstall())
                "openInstallSettings" -> result.success(openInstallSettings())
                "verify" -> {
                    val path = call.argument<String>("path").orEmpty()
                    val expected = call.argument<String>("sha256").orEmpty()
                    thread {
                        val ok = runCatching { sha256(File(path)).equals(expected, ignoreCase = true) }.getOrDefault(false)
                        activity.runOnUiThread { result.success(ok) }
                    }
                }
                "install" -> result.success(install(File(call.argument<String>("path").orEmpty())))
                "playUpdate" -> playUpdate(result)
                else -> result.notImplemented()
            }
        }
    }

    /** Borra los APK ya instalados (o más viejos): cada uno pesa unos 40 MB */
    @Suppress("DEPRECATION")
    private fun cleanUp() = thread {
        runCatching {
            val info = activity.packageManager.getPackageInfo(activity.packageName, 0)
            val installed = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) info.longVersionCode else info.versionCode.toLong()
            File(activity.cacheDir, "updates").listFiles()
                ?.filter { (it.name.substringBefore(".").toLongOrNull() ?: 0) <= installed }
                ?.forEach { it.delete() }
        }
    }

    private fun canInstall(): Boolean =
        Build.VERSION.SDK_INT < Build.VERSION_CODES.O || activity.packageManager.canRequestPackageInstalls()

    private fun openInstallSettings(): Boolean = runCatching {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            activity.startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.fromParts("package", activity.packageName, null)))
        }
        true
    }.getOrDefault(false)

    private fun install(apk: File): Boolean = runCatching {
        val uri = FileProvider.getUriForFile(activity, "${activity.packageName}.updates", apk)
        activity.startActivity(
            Intent(Intent.ACTION_VIEW)
                .setDataAndType(uri, "application/vnd.android.package-archive")
                .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK),
        )
        true
    }.getOrDefault(false)

    private fun sha256(file: File): String {
        val digest = MessageDigest.getInstance("SHA-256")
        file.inputStream().use { input ->
            val buffer = ByteArray(1 shl 16)
            while (true) {
                val read = input.read(buffer)
                if (read < 0) break
                digest.update(buffer, 0, read)
            }
        }
        return digest.digest().joinToString("") { "%02x".format(it) }
    }

    /** Pantalla de actualización de Google Play (con su propio avance). false = la tienda no tiene una versión más nueva */
    private fun playUpdate(result: MethodChannel.Result) {
        val manager = AppUpdateManagerFactory.create(activity)
        manager.appUpdateInfo
            .addOnSuccessListener { info ->
                val available = info.updateAvailability() == UpdateAvailability.UPDATE_AVAILABLE ||
                    info.updateAvailability() == UpdateAvailability.DEVELOPER_TRIGGERED_UPDATE_IN_PROGRESS
                if (!available || !info.isUpdateTypeAllowed(AppUpdateType.IMMEDIATE)) {
                    result.success(false)
                    return@addOnSuccessListener
                }
                val started = runCatching {
                    manager.startUpdateFlow(info, activity, AppUpdateOptions.newBuilder(AppUpdateType.IMMEDIATE).build())
                }.isSuccess
                result.success(started)
            }
            .addOnFailureListener { result.success(false) }
    }
}
