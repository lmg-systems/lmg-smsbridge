plugins {
    id("com.android.application") version "8.7.3" apply false
    id("org.jetbrains.kotlin.android") version "2.0.21" apply false
    id("org.jetbrains.kotlin.plugin.compose") version "2.0.21" apply false
}

// Build outputs live outside the project folder: cloud-synced folders break Gradle's caches.
val outside = File(System.getProperty("user.home"), ".cache/lmg-smsbridge/build")
allprojects {
    layout.buildDirectory.set(File(outside, project.name))
}
